<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use ZipArchive;

class MaterialTextExtractor
{
    private const MAX_FILE_BYTES = 20_000_000;
    private const MAX_TEXT_BYTES = 500_000;
    private const MAX_ARCHIVE_BYTES = 60_000_000;
    private const MAX_ARCHIVE_MEMBERS = 5_000;

    public function __construct(private readonly OpenXmlPreviewService $officeDocuments) {}

    public function extract(string $path, string $filename, int $materialId): array
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        try {
            if (!is_file($path) || filesize($path) > self::MAX_FILE_BYTES) {
                throw new \RuntimeException('The file is missing or exceeds the text extraction limit.');
            }

            $text = match ($extension) {
                'txt' => $this->plainText($path),
                'docx' => $this->documentText($this->officeDocuments->document($path)),
                'xlsx' => $this->spreadsheetText($this->officeDocuments->spreadsheet($path)),
                'pptx' => $this->presentationText($path),
                'pdf' => $this->pdfText($path),
                default => '',
            };
        } catch (\RuntimeException $exception) {
            Log::warning('Auto-review could not extract material text.', [
                'material_id' => $materialId,
                'extension' => $extension,
                'reason' => $exception->getMessage(),
            ]);

            $text = '';
        }

        $text = $this->cleanText($text);
        $text = mb_substr($text, 0, self::MAX_TEXT_BYTES);

        return [
            'text' => $text,
            'readable' => mb_strlen(trim($text)) >= 30,
            'reason' => mb_strlen(trim($text)) < 30 ? 'Too little readable text was extracted; the file may be scanned or unsupported.' : null,
        ];
    }

    private function plainText(string $path): string
    {
        $text = file_get_contents($path);
        if (!is_string($text)) {
            throw new \RuntimeException('The text file could not be read.');
        }

        return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    private function documentText(array $document): string
    {
        $parts = [];
        foreach ($document['blocks'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'table') {
                foreach ($block['rows'] ?? [] as $row) {
                    $parts[] = implode(' ', $row);
                }
            } elseif (isset($block['text'])) {
                $parts[] = $block['text'];
            }
        }

        return implode("\n", $parts);
    }

    private function spreadsheetText(array $spreadsheet): string
    {
        $parts = [];
        foreach ($spreadsheet['sheets'] ?? [] as $sheet) {
            $parts[] = (string) ($sheet['name'] ?? '');
            foreach ($sheet['rows'] ?? [] as $row) {
                $parts[] = implode(' ', $row);
            }
        }

        return implode("\n", $parts);
    }

    private function presentationText(string $path): string
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true || $zip->numFiles > self::MAX_ARCHIVE_MEMBERS) {
            throw new \RuntimeException('The presentation could not be opened safely.');
        }

        try {
            $totalBytes = 0;
            $slides = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if (!is_array($stat)) {
                    continue;
                }
                $member = (string) ($stat['name'] ?? '');
                $totalBytes += (int) ($stat['size'] ?? 0);
                if ($totalBytes > self::MAX_ARCHIVE_BYTES) {
                    throw new \RuntimeException('The presentation exceeds the extraction limit.');
                }
                if (preg_match('#^ppt/slides/slide\d+\.xml$#', $member)) {
                    $slides[$member] = $index;
                }
            }

            uksort($slides, fn (string $left, string $right): int => (int) preg_replace('/\D/', '', basename($left, '.xml')) <=> (int) preg_replace('/\D/', '', basename($right, '.xml')));
            $parts = [];
            $textBytes = 0;
            foreach (array_slice($slides, 0, 100, true) as $member => $index) {
                $stat = $zip->statIndex($index);
                if ((int) ($stat['size'] ?? 0) > 9_000_000) {
                    continue;
                }
                $xml = $zip->getFromIndex($index);
                if (!is_string($xml) || strlen($xml) > 9_000_000) {
                    continue;
                }
                $document = new \DOMDocument();
                $previous = libxml_use_internal_errors(true);
                $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT);
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
                if (!$loaded || $document->doctype) {
                    continue;
                }
                foreach ((new \DOMXPath($document))->query('//*[local-name()="t"]') ?: [] as $node) {
                    $parts[] = $node->textContent;
                    $textBytes += strlen($node->textContent);
                    if ($textBytes >= self::MAX_TEXT_BYTES) {
                        break 2;
                    }
                }
            }

            return implode(' ', $parts);
        } finally {
            $zip->close();
        }
    }

    private function pdfText(string $path): string
    {
        $bytes = file_get_contents($path);
        if (!is_string($bytes) || strlen($bytes) > self::MAX_FILE_BYTES) {
            throw new \RuntimeException('The PDF could not be read within the extraction limit.');
        }

        preg_match_all('/(\d+)\s+\d+\s+obj\b(.*?)endobj/s', $bytes, $matches, PREG_SET_ORDER);
        $objects = [];
        foreach (array_slice($matches, 0, 10_000) as $match) {
            $objects[(int) $match[1]] = $match[2];
        }

        $streams = [];
        foreach ($objects as $objectId => $object) {
            $stream = $this->decodePdfStream($object);
            if ($stream !== null) {
                $streams[$objectId] = $stream;
            }
        }

        $fontMappings = [];
        foreach ($objects as $objectId => $object) {
            if (preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/', $object, $toUnicode) && isset($streams[(int) $toUnicode[1]])) {
                $fontMappings[$objectId] = $this->parseToUnicodeMap($streams[(int) $toUnicode[1]]);
            }
        }

        $pageContents = [];
        foreach ($objects as $object) {
            if (!preg_match('/\/Type\s*\/Page\b/', $object)) {
                continue;
            }

            $pageFonts = [];
            if (preg_match('/\/Font\s*<<(.*?)>>/s', $object, $fontDictionary)) {
                preg_match_all('/\/([A-Za-z0-9]+)\s+(\d+)\s+\d+\s+R/', $fontDictionary[1], $fontReferences, PREG_SET_ORDER);
                foreach ($fontReferences as $fontReference) {
                    $fontId = (int) $fontReference[2];
                    if (isset($fontMappings[$fontId])) {
                        $pageFonts[$fontReference[1]] = $fontMappings[$fontId];
                    }
                }
            }

            if (preg_match('/\/Contents\s*\[([^\]]*)\]/s', $object, $contentArray)) {
                preg_match_all('/(\d+)\s+\d+\s+R/', $contentArray[1], $contentReferences);
                $contentIds = array_map('intval', $contentReferences[1]);
            } elseif (preg_match('/\/Contents\s+(\d+)\s+\d+\s+R/', $object, $contentReference)) {
                $contentIds = [(int) $contentReference[1]];
            } else {
                $contentIds = [];
            }

            foreach ($contentIds as $contentId) {
                if (isset($streams[$contentId])) {
                    $pageContents[] = [$streams[$contentId], $pageFonts];
                }
            }
        }

        if (!$pageContents) {
            $pageContents = array_map(static fn (string $stream): array => [$stream, []], array_values($streams));
        }

        $parts = [];
        $processedBytes = 0;
        foreach (array_slice($pageContents, 0, 128) as [$contents, $pageFonts]) {
            $processedBytes += strlen($contents);
            if ($processedBytes > self::MAX_TEXT_BYTES) {
                break;
            }

            preg_match_all('/\bBT\b(.*?)\bET\b/s', $contents, $textBlocks);
            foreach ($textBlocks[1] as $textBlock) {
                preg_match_all('/\/([A-Za-z0-9]+)\s+[\d.]+\s+Tf/', $textBlock, $fontSelections);
                $selectedFonts = $fontSelections[1] ?? [];
                $selectedFont = $selectedFonts ? $selectedFonts[count($selectedFonts) - 1] : null;
                $fontMap = $selectedFont !== null ? ($pageFonts[$selectedFont] ?? []) : [];
                preg_match_all('/(\[(?:\\\\.|[^\]])*\]|\((?:\\\\.|[^\\\\)])*\)|<[0-9A-Fa-f]+>)\s*(?:Tj|TJ|\'|")/s', $textBlock, $textOperands);
                $blockText = '';
                foreach ($textOperands[1] as $operand) {
                    preg_match_all('/<([0-9A-Fa-f]+)>|\(((?:\\\\.|[^\\\\)])*)\)/s', $operand, $strings, PREG_SET_ORDER);
                    foreach ($strings as $string) {
                        if (isset($string[1]) && $string[1] !== '') {
                            $blockText .= $fontMap
                                ? $this->decodeMappedPdfString($string[1], $fontMap)
                                : $this->decodeHexPdfString($string[1]);
                        } elseif (isset($string[2])) {
                            $blockText .= $this->decodePdfString($string[2]);
                        }
                    }
                }
                if ($blockText !== '') {
                    $parts[] = $blockText;
                }
            }
        }

        return implode(' ', $parts);
    }

    private function decodePdfStream(string $object): ?string
    {
        if (!preg_match('/^(.*?)\bstream\r?\n/s', $object, $streamMatch, PREG_OFFSET_CAPTURE)
            || !preg_match('/\/Length\s+(\d+)\b(?!\s+\d+\s+R)/', $streamMatch[1][0], $lengthMatch)) {
            return null;
        }

        $dataStart = $streamMatch[0][1] + strlen($streamMatch[0][0]);
        $length = (int) $lengthMatch[1];
        if ($length > strlen($object) - $dataStart
            || !preg_match('/^(?:\r?\n)?endstream\b/', substr($object, $dataStart + $length, 16))) {
            return null;
        }

        $contents = substr($object, $dataStart, $length);
        $filters = [];
        if (preg_match('/\/Filter\s*(\[[^\]]*\]|\/[A-Za-z0-9]+)/s', $streamMatch[1][0], $filterMatch)) {
            preg_match_all('/\/([A-Za-z0-9]+)/', $filterMatch[1], $filterNames);
            $filters = $filterNames[1] ?? [];
        }

        foreach ($filters as $filter) {
            if ($filter === 'ASCII85Decode') {
                $contents = $this->decodeAscii85($contents);
            } elseif ($filter === 'FlateDecode') {
                $inflated = @gzuncompress($contents, self::MAX_TEXT_BYTES);
                if (!is_string($inflated)) {
                    $inflated = @gzinflate(substr($contents, 2), self::MAX_TEXT_BYTES);
                }
                $contents = is_string($inflated) ? $inflated : null;
            } else {
                return null;
            }

            if (!is_string($contents) || strlen($contents) > self::MAX_TEXT_BYTES) {
                return null;
            }
        }

        return $contents;
    }

    private function parseToUnicodeMap(string $cmap): array
    {
        $mapping = [];
        preg_match_all('/\d+\s+beginbfchar(.*?)endbfchar/s', $cmap, $characterBlocks);
        foreach ($characterBlocks[1] as $block) {
            preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $pairs, PREG_SET_ORDER);
            foreach ($pairs as $pair) {
                $mapping[strtoupper($pair[1])] = $this->decodeUnicodeCMapValue($pair[2]);
            }
        }

        preg_match_all('/\d+\s+beginbfrange(.*?)endbfrange/s', $cmap, $rangeBlocks);
        foreach ($rangeBlocks[1] as $block) {
            preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(?:<([0-9A-Fa-f]+)>|\[((?:\s*<[0-9A-Fa-f]+>\s*)+)\])/s', $block, $ranges, PREG_SET_ORDER);
            foreach ($ranges as $range) {
                $start = hexdec($range[1]);
                $end = hexdec($range[2]);
                if ($end < $start || $end - $start > 10_000) {
                    continue;
                }
                for ($code = $start; $code <= $end; $code++) {
                    if ($range[3] !== '') {
                        $destination = hexdec($range[3]) + ($code - $start);
                        $value = str_pad(dechex($destination), strlen($range[3]), '0', STR_PAD_LEFT);
                    } else {
                        preg_match_all('/<([0-9A-Fa-f]+)>/', $range[4], $destinations);
                        $value = $destinations[1][$code - $start] ?? '';
                    }
                    if ($value !== '') {
                        $mapping[strtoupper(str_pad(dechex($code), strlen($range[1]), '0', STR_PAD_LEFT))] = $this->decodeUnicodeCMapValue($value);
                    }
                }
            }
        }

        return $mapping;
    }

    private function decodeUnicodeCMapValue(string $hex): string
    {
        $bytes = hex2bin($hex);

        return is_string($bytes) ? mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE') : '';
    }

    private function decodeMappedPdfString(string $hex, array $mapping): string
    {
        $codes = array_keys($mapping);
        usort($codes, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));
        $decoded = '';
        for ($offset = 0, $length = strlen($hex); $offset < $length;) {
            $matched = false;
            foreach ($codes as $code) {
                if (strtoupper(substr($hex, $offset, strlen($code))) === $code) {
                    $decoded .= $mapping[$code];
                    $offset += strlen($code);
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $offset += min(4, $length - $offset);
            }
        }

        return $decoded;
    }

    private function decodeHexPdfString(string $hex): string
    {
        $decoded = hex2bin($hex);
        if (!is_string($decoded)) {
            return '';
        }

        return strlen($decoded) >= 2 && substr($decoded, 0, 2) === "\xFE\xFF"
            ? mb_convert_encoding(substr($decoded, 2), 'UTF-8', 'UTF-16BE')
            : $decoded;
    }

    private function decodeAscii85(string $encoded): ?string
    {
        $encoded = preg_replace('/\s+/', '', $encoded) ?? '';
        if (!str_ends_with($encoded, '~>')) {
            return null;
        }
        $encoded = substr($encoded, 0, -2);
        if (str_starts_with($encoded, '<~')) {
            $encoded = substr($encoded, 2);
        }

        $decoded = '';
        $group = [];
        for ($index = 0, $length = strlen($encoded); $index < $length; $index++) {
            $character = ord($encoded[$index]);
            if ($character === 122) {
                if ($group) {
                    return null;
                }
                $decoded .= "\0\0\0\0";
            } elseif ($character >= 33 && $character <= 117) {
                $group[] = $character - 33;
                if (count($group) === 5) {
                    $value = 0;
                    foreach ($group as $digit) {
                        $value = $value * 85 + $digit;
                    }
                    if ($value > 4_294_967_295) {
                        return null;
                    }
                    $decoded .= pack('N', $value);
                    $group = [];
                }
            } else {
                return null;
            }

            if (strlen($decoded) > self::MAX_TEXT_BYTES) {
                return null;
            }
        }

        if (count($group) === 1) {
            return null;
        }
        if ($group) {
            $remaining = count($group);
            while (count($group) < 5) {
                $group[] = 84;
            }
            $value = 0;
            foreach ($group as $digit) {
                $value = $value * 85 + $digit;
            }
            if ($value > 4_294_967_295) {
                return null;
            }
            $decoded .= substr(pack('N', $value), 0, $remaining - 1);
        }

        return strlen($decoded) <= self::MAX_TEXT_BYTES ? $decoded : null;
    }

    private function decodePdfString(string $text): string
    {
        $text = preg_replace_callback('/\\\\([0-7]{1,3}|.)/s', static function (array $match): string {
            return match ($match[1]) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'b' => "\x08",
                'f' => "\x0C",
                "\n", "\r" => '',
                default => ctype_digit($match[1]) ? chr(octdec($match[1]) % 256) : $match[1],
            };
        }, $text) ?? '';

        return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    private function cleanText(string $text): string
    {
        return trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $text) ?? '');
    }
}
