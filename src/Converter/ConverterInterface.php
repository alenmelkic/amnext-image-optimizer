<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Converter;

/**
 * Contract for image format converters.
 */
interface ConverterInterface {

    /**
     * Convert a source image to the target format.
     *
     * @param string               $source_path Absolute path to the source image.
     * @param string               $dest_path   Absolute path for the output variant.
     * @param array<string, mixed> $options      Converter-specific options (quality, effort, etc.).
     *
     * @return bool True on success, false on failure.
     */
    public function convert( string $source_path, string $dest_path, array $options = [] ): bool;

    /**
     * Get the format name this converter produces.
     *
     * @return string 'avif' or 'webp'.
     */
    public function get_format(): string;

    /**
     * Get the human-readable name for this converter.
     */
    public function get_name(): string;
}
