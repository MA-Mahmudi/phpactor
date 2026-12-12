<?php

namespace Phpactor\Indexer\Model\IndexJob;

use Phpactor\TextDocument\TextDocument;
use Phpactor\TextDocument\TextDocumentBuilder;
use SplFileInfo;

/**
 * Decides whether a file should be indexed at all, and reads it if so.
 */
final class DocumentReader
{
    public function __construct(private ?int $maxFileSizeToIndex)
    {
    }

    public function read(SplFileInfo $fileInfo): ?TextDocument
    {
        $path = $fileInfo->getPathname();
        clearstatcache(true, $path);
        if ($fileInfo->isLink()) {
            return null;
        }

        $size = @filesize($path);
        if (false === $size || (null !== $this->maxFileSizeToIndex && $size >= $this->maxFileSizeToIndex)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if (false === $contents) {
            return null;
        }

        return TextDocumentBuilder::create($contents)->uri($path)->build();
    }
}
