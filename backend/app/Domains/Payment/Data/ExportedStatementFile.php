<?php

namespace App\Domains\Payment\Data;

final readonly class ExportedStatementFile
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $content,
        public string $mimeType,
        public string $filename,
        public string $contentSha256,
        public array $headers,
    ) {}
}
