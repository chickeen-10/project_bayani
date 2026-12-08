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

        preg_match_all('/<<(.*?)>>\s*stream\r?\n(.*?)\r?\nendstream/s', $bytes, $streams, PREG_SET_ORDER);
        $parts = [];
        $processedBytes = 0;
        foreach (array_slice($streams, 0, 128) as $stream) {
            $contents = $stream[2];
            if (str_contains($stream[1], 'FlateDecode')) {
                $contents = @gzuncompress($contents, self::MAX_TEXT_BYTES);
                if (!is_string($contents)) {
                    $contents = @gzinflate(substr($stream[2], 2), self::MAX_TEXT_BYTES);
                }
                if (!is_string($contents)) {
                    continue;
                }
            }
            $processedBytes += strlen($contents);
            if ($processedBytes > self::MAX_TEXT_BYTES) {
                break;
            }
            preg_match_all('/\(((?:\\\\.|[^\\\\)])*)\)\s*(?:Tj|\'|")/s', $contents, $strings);
            foreach ($strings[1] as $string) {
                $parts[] = $this->decodePdfString($string);
            }
            preg_match_all('/<([0-9A-Fa-f]+)>\s*Tj/', $contents, $hexStrings);
            foreach ($hexStrings[1] as $hex) {
                $decoded = hex2bin($hex);
                if (is_string($decoded)) {
                    $parts[] = strlen($decoded) >= 2 && substr($decoded, 0, 2) === "\xFE\xFF"
                        ? mb_convert_encoding(substr($decoded, 2), 'UTF-8', 'UTF-16BE')
                        : $decoded;
                }
            }
        }

        return implode(' ', $parts);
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
