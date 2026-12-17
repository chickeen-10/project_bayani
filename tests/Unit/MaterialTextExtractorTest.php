<?php

namespace Tests\Unit;

use App\Services\MaterialTextExtractor;
use Tests\TestCase;

class MaterialTextExtractorTest extends TestCase
{
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_pdf_text_streams_are_read_and_scanned_files_fall_back_to_unreadable(): void
    {
        $stream = 'BT (Safe PDF learning objectives for Grade 8 learners) Tj ET';
        $pdfPath = $this->temporaryFile("%PDF-1.4\n1 0 obj\n<< /Length ".strlen($stream)." >>\nstream\n".$stream."\nendstream\nendobj\n%%EOF");
        $scannedPath = $this->temporaryFile("%PDF-1.4\n1 0 obj\n<< /Length 0 >>\nstream\n\nendstream\nendobj\n%%EOF");
        $extractor = app(MaterialTextExtractor::class);

        $readable = $extractor->extract($pdfPath, 'lesson.pdf', 10);
        $scanned = $extractor->extract($scannedPath, 'scanned.pdf', 11);

        $this->assertStringContainsString('Safe PDF learning objectives', $readable['text']);
        $this->assertTrue($readable['readable']);
        $this->assertSame('', $scanned['text']);
        $this->assertFalse($scanned['readable']);
        $this->assertStringContainsString('scanned', $scanned['reason']);
    }

    public function test_pdf_ascii85_and_flate_streams_are_extracted_using_the_declared_stream_length(): void
    {
        $text = 'MATATAG Curriculum Araling Panlipunan Grade 8 learning objectives and assessment';
        $encoded = $this->encodeAscii85(gzcompress('BT ('.$text.') Tj ET'));
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Catalog << /Type /Catalog >> >>\nendobj\n"
            .'2 0 obj << /Type /Page /Length '.strlen($encoded).' /Filter [ /ASCII85Decode /FlateDecode ] >>'."\n"
            .'stream'."\n".$encoded.'endstream'."\nendobj\n%%EOF";
        $pdfPath = $this->temporaryFile($pdf);

        $result = app(MaterialTextExtractor::class)->extract($pdfPath, 'lesson.pdf', 12);

        $this->assertTrue($result['readable']);
        $this->assertStringContainsString($text, $result['text']);
    }

    public function test_pdf_text_arrays_are_decoded_with_embedded_unicode_font_maps(): void
    {
        $text = 'MATATAG Curriculum Araling Panlipunan Grade 8 learning objectives and assessment';
        $characters = array_values(array_unique(str_split($text)));
        $characterCodes = [];
        $mapEntries = [];
        foreach ($characters as $index => $character) {
            $code = $index + 1;
            $characterCodes[$character] = sprintf('%04X', $code);
            $mapEntries[] = sprintf('<%04X> <%04X>', $code, ord($character));
        }

        $cmap = "/CIDInit /ProcSet findresource begin\nbegincmap\n".count($mapEntries)
            ." beginbfchar\n".implode("\n", $mapEntries)."\nendbfchar\nendcmap\nend\n";
        $textChunks = array_map(
            static function (string $chunk) use ($characterCodes): string {
                $hex = '';
                foreach (str_split($chunk) as $character) {
                    $hex .= $characterCodes[$character];
                }

                return '<'.$hex.'>';
            },
            str_split($text, 12),
        );
        $content = 'BT /F1 12 Tf ['.implode(' -2 ', $textChunks).'] TJ ET';
        $pdf = "%PDF-1.4\n"
            ."1 0 obj << /Type /Page /Resources << /Font << /F1 2 0 R >> >> /Contents 4 0 R >> endobj\n"
            ."2 0 obj << /Type /Font /Subtype /Type0 /ToUnicode 3 0 R >> endobj\n"
            .'3 0 obj << /Length '.strlen($cmap)." >>\nstream\n".$cmap."\nendstream\nendobj\n"
            .'4 0 obj << /Length '.strlen($content)." >>\nstream\n".$content."\nendstream\nendobj\n%%EOF";
        $pdfPath = $this->temporaryFile($pdf);

        $result = app(MaterialTextExtractor::class)->extract($pdfPath, 'lesson.pdf', 13);

        $this->assertTrue($result['readable']);
        $this->assertStringContainsString($text, $result['text']);
    }

    private function temporaryFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'binaaklatan-auto-review-');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function encodeAscii85(string $bytes): string
    {
        $encoded = '';
        foreach (str_split($bytes, 4) as $chunk) {
            $padding = 4 - strlen($chunk);
            $chunk = str_pad($chunk, 4, "\0");
            $value = unpack('Nvalue', $chunk)['value'];
            if ($padding === 0 && $value === 0) {
                $encoded .= 'z';
                continue;
            }

            $group = '';
            for ($digit = 0; $digit < 5; $digit++) {
                $group = chr(($value % 85) + 33).$group;
                $value = intdiv($value, 85);
            }
            $encoded .= substr($group, 0, 5 - $padding);
        }

        return $encoded.'~>';
    }
}
