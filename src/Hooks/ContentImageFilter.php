<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Hooks;

/**
 * Wraps <img> tags in post content with <picture> AVIF/WebP sources.
 *
 * Classic-editor posts have image URLs baked into post_content, so the
 * metadata-based rewriting (MetadataRewriter/UrlRewriteFilter) never reaches
 * them and the headless frontend receives bare .jpg markup it must render
 * verbatim. This filter upgrades those images at render time:
 *
 *   <img src="photo-1024x683.jpg" srcset="...">
 *   →
 *   <picture>
 *     <source type="image/avif" srcset="photo-1024x683.jpg.avif ...">
 *     <source type="image/webp" srcset="photo-1024x683.jpg.webp ...">
 *     <img src="photo-1024x683.jpg" srcset="...">
 *   </picture>
 *
 * Every emitted variant URL is gated on file_exists() — a <picture> source is
 * selected by MIME type with no HTTP-status fallback, so a guessed URL that
 * 404s renders a permanently broken image. Skipped conversions (tiny files,
 * small dimensions) simply keep their plain <img>.
 *
 * If the referenced .jpg itself is gone (intermediates are deleted after
 * conversion commits), the URL is rewritten to its .webp variant so the
 * fallback <img> src also points at a real file.
 */
final class ContentImageFilter {

    /** @var array<string, bool> Per-request file_exists cache. */
    private static array $exists_cache = [];

    public function register(): void {
        // After shortcodes/blocks (11) so all content <img> markup is final.
        add_filter( 'the_content', [ $this, 'filter_content' ], 20 );
    }

    public function filter_content( string $content ): string {
        if ( stripos( $content, '<img' ) === false ) {
            return $content;
        }

        // Never touch images already inside a <picture> (idempotent when
        // the_content is applied to already-filtered HTML): split existing
        // <picture> elements out and only process the segments between them.
        $segments = preg_split(
            '/(<picture\b[\s\S]*?<\/picture>)/i',
            $content,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );
        if ( $segments === false ) {
            return $content;
        }

        foreach ( $segments as $i => $segment ) {
            if ( stripos( $segment, '<picture' ) === 0 ) {
                continue;
            }
            $segments[ $i ] = (string) preg_replace_callback(
                '/<img\s[^>]*>/i',
                fn( array $m ): string => $this->upgrade_img( $m[0] ),
                $segment
            );
        }

        return implode( '', $segments );
    }

    /**
     * Wrap one <img> tag in <picture> with existing AVIF/WebP variants.
     * Returns the tag unchanged when no variant exists on disk.
     */
    private function upgrade_img( string $img_tag ): string {
        $src = $this->extract_attr( $img_tag, 'src' );
        if ( $src === null ) {
            return $img_tag;
        }

        // Candidate list: srcset entries (url + width descriptor), or the src alone.
        $srcset  = $this->extract_attr( $img_tag, 'srcset' );
        $entries = $srcset !== null ? $this->parse_srcset( $srcset ) : [];
        if ( empty( $entries ) ) {
            $entries = [ [ 'url' => $src, 'descriptor' => '' ] ];
        }

        $avif_entries = [];
        $webp_entries = [];

        foreach ( $entries as $entry ) {
            $suffix = $entry['descriptor'] !== '' ? ' ' . $entry['descriptor'] : '';

            // Committed webp (photo.jpg.webp) — the <img> already serves WebP;
            // only the sibling .avif can improve on it.
            if ( preg_match( '/\.(jpe?g|png)\.webp$/i', $entry['url'] ) ) {
                $avif_url  = preg_replace( '/\.webp$/i', '.avif', $entry['url'] );
                $avif_path = $this->url_to_path( $avif_url, '/\.(jpe?g|png)\.avif$/i' );
                if ( $avif_path !== null && $this->exists_cached( $avif_path ) ) {
                    $avif_entries[] = $avif_url . $suffix;
                }
                continue;
            }

            $path = $this->url_to_path( $entry['url'] );
            if ( $path === null ) {
                continue;
            }

            if ( $this->exists_cached( $path . '.webp' ) ) {
                $webp_entries[] = $entry['url'] . '.webp' . $suffix;
            }
            if ( $this->exists_cached( $path . '.avif' ) ) {
                $avif_entries[] = $entry['url'] . '.avif' . $suffix;
            }
        }

        // Fallback <img> must also reference a real file: converted attachments
        // have their sized .jpg intermediates deleted, so point dead URLs at
        // their .webp variant.
        $img_tag = $this->fix_dead_urls( $img_tag, $entries, $src );

        if ( empty( $webp_entries ) && empty( $avif_entries ) ) {
            return $img_tag;
        }

        $sizes      = $this->extract_attr( $img_tag, 'sizes' );
        $sizes_attr = $sizes !== null ? ' sizes="' . esc_attr( $sizes ) . '"' : '';

        $sources = '';
        if ( ! empty( $avif_entries ) ) {
            $sources .= '<source type="image/avif" srcset="' . esc_attr( implode( ', ', $avif_entries ) ) . '"' . $sizes_attr . '>';
        }
        if ( ! empty( $webp_entries ) ) {
            $sources .= '<source type="image/webp" srcset="' . esc_attr( implode( ', ', $webp_entries ) ) . '"' . $sizes_attr . '>';
        }

        return '<picture>' . $sources . $img_tag . '</picture>';
    }

    /**
     * Rewrite src/srcset URLs whose file no longer exists to their .webp
     * variant, so the plain <img> fallback never references a deleted file.
     *
     * @param array<array{url: string, descriptor: string}> $entries
     */
    private function fix_dead_urls( string $img_tag, array $entries, string $src ): string {
        $urls   = array_column( $entries, 'url' );
        $urls[] = $src;

        foreach ( array_unique( $urls ) as $url ) {
            $path = $this->url_to_path( $url );
            if ( $path === null || $this->exists_cached( $path ) ) {
                continue;
            }
            if ( $this->exists_cached( $path . '.webp' ) ) {
                // Boundary-anchored so a URL that is a suffix of another
                // (lovi.jpg vs naslovna-lovi.jpg) can't corrupt the longer one.
                $img_tag = (string) preg_replace(
                    '/(?<=["\'\s,])' . preg_quote( $url, '/' ) . '(?=["\'\s,])/',
                    $url . '.webp',
                    $img_tag
                );
            }
        }

        return $img_tag;
    }

    /** Extract one attribute value from a tag; null when absent. */
    private function extract_attr( string $tag, string $attr ): ?string {
        if ( preg_match( '/\b' . $attr . '=["\']([^"\']*)["\']/i', $tag, $m ) ) {
            return $m[1];
        }
        return null;
    }

    /**
     * @return array<array{url: string, descriptor: string}>
     */
    private function parse_srcset( string $srcset ): array {
        $entries = [];
        foreach ( explode( ',', $srcset ) as $chunk ) {
            $parts = preg_split( '/\s+/', trim( $chunk ) );
            if ( empty( $parts[0] ) ) {
                continue;
            }
            $entries[] = [
                'url'        => $parts[0],
                'descriptor' => $parts[1] ?? '',
            ];
        }
        return $entries;
    }

    /**
     * Map an uploads URL (absolute or relative, any origin) to a filesystem
     * path. URLs must match $ext_pattern (default: bare .jpg/.jpeg/.png) —
     * everything else returns null.
     */
    private function url_to_path( string $url, string $ext_pattern = '/\.(jpe?g|png)$/i' ): ?string {
        if ( ! preg_match( $ext_pattern, $url ) || strpos( $url, '?' ) !== false ) {
            return null;
        }

        $uploads_marker = '/wp-content/uploads/';
        $pos            = strpos( $url, $uploads_marker );
        if ( $pos === false ) {
            return null;
        }

        $upload_dir  = wp_get_upload_dir();
        $upload_base = wp_normalize_path( $upload_dir['basedir'] );
        $relative    = substr( $url, $pos + strlen( $uploads_marker ) );
        $candidate   = wp_normalize_path( $upload_dir['basedir'] . '/' . $relative );

        // Reject path traversal — result must stay within the uploads directory.
        if ( strpos( $candidate, $upload_base ) !== 0 ) {
            return null;
        }

        return $candidate;
    }

    private function exists_cached( string $path ): bool {
        if ( ! isset( self::$exists_cache[ $path ] ) ) {
            self::$exists_cache[ $path ] = file_exists( $path );
        }

        return self::$exists_cache[ $path ];
    }
}
