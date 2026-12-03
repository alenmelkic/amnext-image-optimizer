<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Repository;

/**
 * CRUD operations on the {prefix}amnext_io_status table.
 *
 * Every query uses $wpdb->prepare(). No string concatenation for values.
 */
final class StatusRepository {

    private function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'amnext_io_status';
    }

    /**
     * Insert or update a variant status row.
     *
     * Uses INSERT ... ON DUPLICATE KEY UPDATE on the UNIQUE KEY (attachment_id, size_name, format).
     *
     * @return int Affected row count (1 = inserted, 2 = updated per MySQL convention).
     */
    public function upsert(
        int $attachment_id,
        string $size_name,
        string $format,
        string $status,
        ?string $error_msg = null,
        ?int $file_size = null
    ): int {
        global $wpdb;

        $table        = $this->table();
        $now          = current_time( 'mysql', true );
        $processed_at = in_array( $status, [ 'done', 'failed', 'skipped' ], true ) ? $now : null;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$table}
                    (attachment_id, size_name, format, status, error_msg, file_size, processed_at, created_at)
                VALUES (%d, %s, %s, %s, %s, %s, %s, %s)
                ON DUPLICATE KEY UPDATE
                    status       = VALUES(status),
                    error_msg    = VALUES(error_msg),
                    file_size    = VALUES(file_size),
                    processed_at = VALUES(processed_at)",
                $attachment_id,
                $size_name,
                $format,
                $status,
                $error_msg,
                $file_size,
                $processed_at,
                $now
            )
        );

        return (int) $wpdb->rows_affected;
    }

    /**
     * Get all status rows for an attachment.
     *
     * @return array<int, object{id: int, attachment_id: int, size_name: string, format: string, status: string, error_msg: ?string, file_size: ?int, processed_at: ?string, created_at: string}>
     */
    public function get_by_attachment( int $attachment_id ): array {
        global $wpdb;

        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE attachment_id = %d ORDER BY size_name, format",
                $attachment_id
            )
        );
    }

    /**
     * Get aggregate counts for the dashboard.
     *
     * @return array{total: int, done: int, pending: int, processing: int, failed: int, skipped: int}
     */
    public function get_counts(): array {
        global $wpdb;

        $table = $this->table();

        // Table name is $wpdb->prefix (server config) + fixed suffix — not user input.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            "SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status",
            OBJECT
        );

        $counts = [
            'total'      => 0,
            'done'       => 0,
            'pending'    => 0,
            'processing' => 0,
            'failed'     => 0,
            'skipped'    => 0,
        ];

        foreach ( $rows as $row ) {
            $s = $row->status;
            if ( isset( $counts[ $s ] ) ) {
                $counts[ $s ] = (int) $row->cnt;
            }
            $counts['total'] += (int) $row->cnt;
        }

        return $counts;
    }

    /**
     * Get recent failures for the admin UI.
     *
     * @return array<int, object>
     */
    public function get_recent_failures( int $limit = 20 ): array {
        global $wpdb;

        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE status = 'failed' ORDER BY processed_at DESC LIMIT %d",
                $limit
            )
        );
    }

    /**
     * Get recent skipped items for the admin UI.
     *
     * @return array<int, object>
     */
    public function get_recent_skipped( int $limit = 20 ): array {
        global $wpdb;

        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE status = 'skipped' ORDER BY processed_at DESC LIMIT %d",
                $limit
            )
        );
    }

    /**
     * Delete all rows for an attachment. Used by DeleteHook.
     *
     * @return int Number of rows deleted.
     */
    public function delete_by_attachment( int $attachment_id ): int {
        global $wpdb;

        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->delete(
            $table,
            [ 'attachment_id' => $attachment_id ],
            [ '%d' ]
        );

        return (int) $wpdb->rows_affected;
    }

    /**
     * Reset all failed rows back to pending. For "Retry Failed" admin button.
     *
     * @return int Number of rows reset.
     */
    public function reset_failed(): int {
        global $wpdb;

        $table = $this->table();

        // Table name is $wpdb->prefix (server config) + fixed suffix — not user input.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query(
            "UPDATE {$table} SET status = 'pending', error_msg = NULL, processed_at = NULL, attempts = 0, claimed_at = NULL WHERE status = 'failed'"
        );

        return (int) $wpdb->rows_affected;
    }

    /**
     * Clear all rows from the status table. For "Clear Status Table" admin button.
     *
     * @return int Number of rows deleted.
     */
    public function clear_all(): int {
        global $wpdb;

        $table = $this->table();

        // Table name is $wpdb->prefix (server config) + fixed suffix — not user input.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query( "DELETE FROM {$table}" );

        return (int) $wpdb->rows_affected;
    }

    /**
     * Get distinct attachment IDs that have at least one pending row.
     * Used by BatchProcessor to fetch the next chunk of work.
     *
     * @return int[] Attachment IDs.
     */
    public function get_pending_attachments( int $limit ): array {
        global $wpdb;

        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $rows = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT attachment_id FROM {$table} WHERE status = 'pending' ORDER BY attachment_id ASC LIMIT %d",
                $limit
            )
        );

        return array_map( 'intval', $rows );
    }

    /**
     * Get all pending rows for a specific attachment.
     *
     * @return array<int, object{id: int, size_name: string, format: string}>
     */
    public function get_pending_for_attachment( int $attachment_id ): array {
        global $wpdb;

        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, size_name, format FROM {$table} WHERE attachment_id = %d AND status = 'pending'",
                $attachment_id
            )
        );
    }

    /**
     * Mark a row as processing (in-progress lock).
     *
     * Records the claim time and bumps the attempt counter so the watchdog
     * can requeue rows whose worker died and give up after repeated failures.
     */
    public function mark_processing( int $row_id ): void {
        global $wpdb;

        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table}
                 SET status = 'processing', claimed_at = %s, attempts = attempts + 1
                 WHERE id = %d AND status = 'pending'",
                current_time( 'mysql', true ),
                $row_id
            )
        );
    }

    /**
     * Recover rows stuck in 'processing' (worker died mid-run, PHP timeout, …).
     *
     * Rows claimed longer than $stale_minutes ago:
     *   - with attempts >= $max_attempts → 'failed' (visible in dashboard)
     *   - otherwise → back to 'pending' for retry
     *
     * Rows with NULL claimed_at (pre-0.4.0 leftovers) are treated as stale.
     *
     * @return array{failed: int, requeued: int}
     */
    public function release_stale( int $stale_minutes = 10, int $max_attempts = 3 ): array {
        global $wpdb;

        $table  = $this->table();
        $now    = current_time( 'mysql', true );
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - $stale_minutes * MINUTE_IN_SECONDS );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table}
                 SET status = 'failed',
                     error_msg = CONCAT('Gave up after ', attempts, ' attempts (worker died or timed out)'),
                     processed_at = %s
                 WHERE status = 'processing'
                   AND ( claimed_at IS NULL OR claimed_at < %s )
                   AND attempts >= %d",
                $now,
                $cutoff,
                $max_attempts
            )
        );
        $failed = (int) $wpdb->rows_affected;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table}
                 SET status = 'pending', claimed_at = NULL
                 WHERE status = 'processing'
                   AND ( claimed_at IS NULL OR claimed_at < %s )",
                $cutoff
            )
        );
        $requeued = (int) $wpdb->rows_affected;

        return [
            'failed'   => $failed,
            'requeued' => $requeued,
        ];
    }

    /**
     * Per-attachment conversion state, one GROUP BY query for a set of IDs.
     *
     * State: 'converting' (pending/processing rows), 'failed' (failures, nothing
     * in flight), 'complete' (all rows done/skipped), 'unknown' (no rows — image
     * predates the plugin; callers must treat it as complete).
     *
     * @param int[] $ids
     * @return array<int, array{state: string, pending: int, processing: int, failed: int, done: int, skipped: int}>
     */
    public function get_states_for_attachments( array $ids ): array {
        global $wpdb;

        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
        if ( empty( $ids ) ) {
            return [];
        }

        $table        = $this->table();
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT attachment_id, status, COUNT(*) AS cnt
                 FROM {$table}
                 WHERE attachment_id IN ({$placeholders})
                 GROUP BY attachment_id, status",
                ...$ids
            )
        );

        $by_attachment = [];
        foreach ( $rows as $row ) {
            $by_attachment[ (int) $row->attachment_id ][ $row->status ] = (int) $row->cnt;
        }

        $states = [];
        foreach ( $ids as $id ) {
            $counts     = $by_attachment[ $id ] ?? [];
            $pending    = $counts['pending'] ?? 0;
            $processing = $counts['processing'] ?? 0;
            $failed     = $counts['failed'] ?? 0;

            if ( empty( $counts ) ) {
                $state = 'unknown';
            } elseif ( ( $pending + $processing ) > 0 ) {
                $state = 'converting';
            } elseif ( $failed > 0 ) {
                $state = 'failed';
            } else {
                $state = 'complete';
            }

            $states[ $id ] = [
                'state'      => $state,
                'pending'    => $pending,
                'processing' => $processing,
                'failed'     => $failed,
                'done'       => $counts['done'] ?? 0,
                'skipped'    => $counts['skipped'] ?? 0,
            ];
        }

        return $states;
    }

    /**
     * Attachments whose conversion finished (all rows terminal, ≥1 done) but
     * whose metadata was never rewritten to .webp primary — a worker died
     * between conversion and MetadataRewriter. The watchdog re-runs the
     * finalize pass for these.
     *
     * @return int[] Attachment IDs.
     */
    public function get_attachments_needing_finalize( int $limit = 10 ): array {
        global $wpdb;

        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT s.attachment_id
                 FROM {$table} s
                 INNER JOIN {$wpdb->postmeta} pm
                     ON pm.post_id = s.attachment_id
                    AND pm.meta_key = '_wp_attached_file'
                 WHERE pm.meta_value NOT LIKE %s
                 GROUP BY s.attachment_id
                 HAVING SUM(s.status IN ('pending','processing')) = 0
                    AND SUM(s.status = 'done') > 0
                 LIMIT %d",
                '%.webp',
                $limit
            )
        );

        return array_map( 'intval', $rows );
    }

    /**
     * Check if there are any rows still processing or pending.
     */
    public function has_work_remaining(): bool {
        global $wpdb;

        $table = $this->table();

        // Table name is $wpdb->prefix (server config) + fixed suffix — not user input.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table} WHERE status IN ('pending', 'processing')"
        );

        return $count > 0;
    }
}
