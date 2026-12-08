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

    private function temporaryFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bayani-auto-review-');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return $path;
    }
}
