<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

/**
 * Moves original full-size JPG/PNG to /uploads/originals/ after conversion.
 *
 * This allows offloading originals to external/cold storage while keeping
 * AVIF/WebP variants in the standard uploads path.
 *
 * Directory structure preserved:
 *   /uploads/2026/05/photo.jpg         → /uploads/originals/2026/05/photo.jpg
 *   /uploads/2026/05/photo.jpg.avif    → stays in place
 *   /uploads/2026/05/photo.jpg.webp    → stays in place
 *
 * Called AFTER MetadataRewriter has updated WP to point at .webp.
 * The original JPG/PNG is no longer referenced by WP metadata.
 */
final class OriginalsArchiver {

    private const ARCHIVE_SUBDIR = 'originals';

    /**
     * Archive an original JPG/PNG file given its explicit path.
     *
     * Called BEFORE resize and conversion. The true full-resolution original
     * is moved to /uploads/originals/ so it's preserved untouched.
     * The working copy at the original path will then be resized and converted.
     *
     * Note: we COPY (not move) because ConversionJob still needs the file
     * at the original path for resize + conversion. The original path file
     * will later be overwritten by the resize and eventually replaced by .webp.
     *
     * @param int             $attachment_id
     * @param string          $original_path Absolute path to the original JPG/PNG.
     * @param VariantResolver $resolver      (unused after v0.3.1 but kept for API compat)
     * @return bool True if file was archived, false otherwise.
     */
    public function archive_if_original( int $attachment_id, string $original_path, VariantResolver $resolver ): bool {
        $settings = get_option( 'amnext_io_settings', [] );
        if ( empty( $settings['primary_webp_with_archive'] ) ) {
            return false;
        }

        $original_path = wp_normalize_path( $original_path );

        // Skip if the path already ends in .webp/.avif (not an original).
        if ( preg_match( '/\.(webp|avif)$/i', $original_path ) ) {
            return false;
        }

        if ( ! file_exists( $original_path ) ) {
            return false;
        }

        $archive_path = $this->get_archive_path( $original_path );
        if ( $archive_path === null ) {
            return false; // Path outside uploads — refuse.
        }

        // Already archived (idempotent).
        if ( $this->exists_in_archive( $original_path ) ) {
            return false;
        }

        // COPY (not move) — ConversionJob needs the file for resize + convert.
        return $this->copy_file( $original_path, $archive_path, $attachment_id );
    }

    /**
     * Copy a file to the archive directory (preserves source for further processing).
     */
    private function copy_file( string $source, string $dest, int $attachment_id ): bool {
        $dest_dir = dirname( $dest );
        if ( ! wp_mkdir_p( $dest_dir ) ) {
            error_log( '[amnext-io] Failed to create archive directory: ' . $dest_dir );
            return false;
        }

        $copied = @copy( $source, $dest );

        if ( $copied ) {
            error_log( sprintf(
                '[amnext-io] Archived original (copy) for attachment #%d: %s',
                $attachment_id,
                wp_basename( $source )
            ) );
        } else {
            error_log( sprintf(
                '[amnext-io] Failed to archive (copy) for attachment #%d: %s',
                $attachment_id,
                $source
            ) );
        }

        return $copied;
    }

    /**
     * Move a file to the archive directory.
     */
    private function move_file( string $source, string $dest, int $attachment_id ): bool {
        $dest_dir = dirname( $dest );
        if ( ! wp_mkdir_p( $dest_dir ) ) {
            error_log( '[amnext-io] Failed to create archive directory: ' . $dest_dir );
            return false;
        }

        // Atomic move.
        $moved = @rename( $source, $dest );

        if ( ! $moved ) {
            // Fallback: copy + delete (rename fails across filesystem boundaries).
            if ( @copy( $source, $dest ) ) {
                wp_delete_file( $source );
                $moved = true;
            }
        }

        if ( $moved ) {
            error_log( sprintf(
                '[amnext-io] Archived original for attachment #%d: %s',
                $attachment_id,
                wp_basename( $source )
            ) );
        } else {
            error_log( sprintf(
                '[amnext-io] Failed to archive for attachment #%d: %s',
                $attachment_id,
                $source
            ) );
        }

        return $moved;
    }

    /**
     * Compute the archive path for an original file.
     *
     * /uploads/2026/05/photo.jpg → /uploads/originals/2026/05/photo.jpg
     */
    /**
     * @return string|null Null if path is outside uploads directory (rejects traversal).
     */
    public function get_archive_path( string $original_path ): ?string {
        $upload_dir = wp_normalize_path( wp_get_upload_dir()['basedir'] );
        $normalized = wp_normalize_path( $original_path );

        if ( strpos( $normalized, $upload_dir ) !== 0 ) {
            // Refuse to operate outside uploads directory.
            return null;
        }

        $relative = substr( $normalized, strlen( $upload_dir ) );
        return $upload_dir . '/' . self::ARCHIVE_SUBDIR . $relative;
    }

    /**
     * Check if the original has already been moved to archive.
     */
    public function exists_in_archive( string $original_path ): bool {
        $archive_path = $this->get_archive_path( $original_path );
        return $archive_path !== null && file_exists( $archive_path );
    }

    /**
     * Delete an archived original (used by DeleteHook).
     *
     * @return bool True if file was deleted, false if not found.
     */
    public function delete_archived( string $original_path ): bool {
        $archive_path = $this->get_archive_path( $original_path );

        if ( $archive_path !== null && file_exists( $archive_path ) ) {
            wp_delete_file( $archive_path );
            return true;
        }

        return false;
    }

    /**
     * Get the archive base directory path.
     */
    public static function get_archive_base_dir(): string {
        $upload_dir = wp_normalize_path( wp_get_upload_dir()['basedir'] );
        return $upload_dir . '/' . self::ARCHIVE_SUBDIR;
    }
}
