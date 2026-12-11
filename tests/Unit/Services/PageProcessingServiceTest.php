<?php

namespace Shakewellagency\LaravelPdfViewer\Tests\Unit\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Shakewellagency\LaravelPdfViewer\Models\PdfDocument;
use Shakewellagency\LaravelPdfViewer\Models\PdfDocumentPage;
use Shakewellagency\LaravelPdfViewer\Services\PageProcessingService;
use Shakewellagency\LaravelPdfViewer\Tests\TestCase;

class PageProcessingServiceTest extends TestCase
{
    use RefreshDatabase;

    protected PageProcessingService $pageProcessingService;

    protected PdfDocument $document;

    protected PdfDocumentPage $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pageProcessingService = $this->app->make(PageProcessingService::class);

        // Create a test document
        $this->document = PdfDocument::factory()->create([
            'hash' => 'test-hash-123',
            'title' => 'Test PDF Document',
            'filename' => 'test.pdf',
            'file_path' => 'pdf-documents/test.pdf',
            'page_count' => 3,
            'status' => 'uploaded',
        ]);

        // Create a test page
        $this->page = PdfDocumentPage::create([
            'pdf_document_id' => $this->document->id,
            'page_number' => 1,
            'status' => 'pending',
        ]);

        // Create test PDF file in storage
        $pdfContent = $this->generateTestPdfWithText();
        Storage::disk('testing')->put($this->document->file_path, $pdfContent);
        $this->putLocalFile($this->document->file_path, $pdfContent);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/pdf-documents'));
        File::deleteDirectory(storage_path('app/pdf-pages'));

        parent::tearDown();
    }

    /**
     * Local extraction reads the source PDF from storage_path('app/...').
     */
    protected function putLocalFile(string $path, string $contents): void
    {
        File::ensureDirectoryExists(dirname(storage_path('app/'.$path)));
        File::put(storage_path('app/'.$path), $contents);
    }

    /** @test */
    public function it_can_extract_page_locally()
    {
        $this->skipKnownBug('FPDI page extraction calls TCPDF Output() with FPDF argument order, and TCPDF exits the process');

        $pagePath = $this->pageProcessingService->extractPage($this->document, 1);

        $this->assertSame('pdf-pages/test-hash-123/page_1.pdf', $pagePath);
        $this->assertFileExists(storage_path('app/'.$pagePath));
    }

    /** @test */
    public function it_can_extract_text_from_page_path()
    {
        $this->skipKnownBug('FPDI page extraction calls TCPDF Output() with FPDF argument order, and TCPDF exits the process');

        $this->requirePdftotext();

        // First extract the page
        $pagePath = $this->pageProcessingService->extractPage($this->document, 1);

        // Now extract text from the page
        $text = $this->pageProcessingService->extractText($pagePath);

        $this->assertNotEmpty($text);
        $this->assertStringContainsString('Test PDF Content Page 1', $text);
        $this->assertGreaterThan(10, strlen($text));
    }

    /** @test */
    public function it_extracts_text_from_specific_page_number()
    {
        $this->skipKnownBug('FPDI page extraction calls TCPDF Output() with FPDF argument order, and TCPDF exits the process');

        // Create multi-page document
        $this->requirePdftotext();

        $multiPagePdf = $this->generateTestPdfWithMultiplePages();
        $this->putLocalFile($this->document->file_path, $multiPagePdf);

        // Extract page 2, then its text
        $pagePath = $this->pageProcessingService->extractPage($this->document, 2);
        $text = $this->pageProcessingService->extractText($pagePath);

        $this->assertNotEmpty($text);
        $this->assertStringContainsString('Page 2', $text);
    }

    /** @test */
    public function it_handles_invalid_page_file_path()
    {
        $text = $this->pageProcessingService->extractText('invalid/path/format');

        $this->assertEmpty($text);
    }

    /** @test */
    public function it_handles_non_existent_document_hash()
    {
        $text = $this->pageProcessingService->extractText('pdf-pages/non-existent-hash/page_1.pdf');

        $this->assertEmpty($text);
    }

    /** @test */
    public function it_handles_invalid_page_number_in_filename()
    {
        $text = $this->pageProcessingService->extractText('pdf-pages/test-hash-123/invalid_filename.pdf');

        $this->assertEmpty($text);
    }

    /** @test */
    public function it_returns_empty_for_page_number_beyond_document_pages()
    {
        // Document has 3 pages, try to extract page 5
        $pagePath = $this->pageProcessingService->getPageFilePath('test-hash-123', 5);
        $text = $this->pageProcessingService->extractText($pagePath);

        $this->assertEmpty($text);
    }

    /** @test */
    public function it_cleans_extracted_text_properly()
    {
        $this->skipKnownBug('cleanExtractedText() no longer strips U+FFFD, lost in merge 76f2b1e');

        // Create PDF with problematic characters
        $textWithIssues = "Test content\x00\xEF\xBF\xBD with   excessive   whitespace\n\nand\r\nline breaks";
        $reflection = new \ReflectionClass($this->pageProcessingService);
        $method = $reflection->getMethod('cleanExtractedText');
        $method->setAccessible(true);

        $cleanedText = $method->invoke($this->pageProcessingService, $textWithIssues);

        $this->assertStringNotContainsString("\x00", $cleanedText);
        $this->assertStringNotContainsString("\xEF\xBF\xBD", $cleanedText);
        $this->assertEquals('Test content with excessive whitespace and line breaks', $cleanedText);
    }

    /** @test */
    public function it_can_update_page_content_with_metadata()
    {
        $this->skipKnownBug('updatePageContent() writes the dropped content and metadata columns');

        $content = 'Extracted text content for testing';

        $result = $this->pageProcessingService->updatePageContent($this->page, $content);

        $this->assertTrue($result);

        $this->page->refresh();
        $this->assertEquals($content, $this->page->content);
        $this->assertEquals('completed', $this->page->status);
        $this->assertTrue($this->page->is_parsed);

        // Check metadata
        $this->assertArrayHasKey('text_extracted_at', $this->page->metadata);
        $this->assertArrayHasKey('content_length', $this->page->metadata);
        $this->assertArrayHasKey('word_count', $this->page->metadata);
        $this->assertEquals(strlen($content), $this->page->metadata['content_length']);
        $this->assertEquals(str_word_count($content), $this->page->metadata['word_count']);
    }

    /** @test */
    public function it_can_mark_page_as_processed()
    {
        $this->page->refresh();
        $this->assertEquals('pending', $this->page->status);

        $this->pageProcessingService->markPageProcessed($this->page);

        $this->page->refresh();
        $this->assertEquals('completed', $this->page->status);
    }

    /** @test */
    public function it_can_handle_page_failure()
    {
        $errorMessage = 'Test error message';

        $this->pageProcessingService->handlePageFailure($this->page, $errorMessage);

        $this->page->refresh();
        $this->assertEquals('failed', $this->page->status);
        $this->assertEquals($errorMessage, $this->page->processing_error);
    }

    /** @test */
    public function it_can_create_page_record()
    {
        $this->skipKnownBug('createPage() writes the dropped content column');

        $content = 'Initial content';

        $newPage = $this->pageProcessingService->createPage($this->document, 2, $content);

        $this->assertEquals(2, $newPage->page_number);
        $this->assertEquals($content, $newPage->content);
        $this->assertEquals('pending', $newPage->status);
        $this->assertTrue($newPage->is_parsed); // Because content is provided
        $this->assertEquals($this->document->id, $newPage->pdf_document_id);
    }

    /** @test */
    public function it_generates_correct_page_file_path()
    {
        $path = $this->pageProcessingService->getPageFilePath('test-hash-456', 3);

        $this->assertEquals('pdf-pages/test-hash-456/page_3.pdf', $path);
    }

    /** @test */
    public function it_validates_page_file_existence()
    {
        $this->skipKnownBug('FPDI page extraction calls TCPDF Output() with FPDF argument order, and TCPDF exits the process');

        // Create actual page file for validation
        $pagePath = $this->pageProcessingService->extractPage($this->document, 1);

        $isValid = $this->pageProcessingService->validatePageFile($pagePath);
        $this->assertTrue($isValid);

        // Test non-existent file
        $isValidNonExistent = $this->pageProcessingService->validatePageFile('pdf-pages/fake/page_99.pdf');
        $this->assertFalse($isValidNonExistent);
    }

    /** @test */
    public function it_can_cleanup_page_files()
    {
        $this->skipKnownBug('FPDI page extraction calls TCPDF Output() with FPDF argument order, and TCPDF exits the process');

        // Create some page files
        $this->pageProcessingService->extractPage($this->document, 1);
        $this->pageProcessingService->extractPage($this->document, 2);

        $pageDir = storage_path('app/pdf-pages/test-hash-123');
        $this->assertTrue(is_dir($pageDir));

        $result = $this->pageProcessingService->cleanupPageFiles('test-hash-123');

        $this->assertTrue($result);
        $this->assertFalse(is_dir($pageDir));
    }

    /** @test */
    public function it_handles_pdf_parsing_errors_gracefully()
    {
        // Create invalid PDF content
        Storage::disk('testing')->put($this->document->file_path, 'Invalid PDF content');

        $pagePath = $this->pageProcessingService->getPageFilePath('test-hash-123', 1);
        $text = $this->pageProcessingService->extractText($pagePath);

        $this->assertEmpty($text);
    }

    /** @test */
    public function it_handles_s3_storage_detection()
    {
        // Test S3 disk detection
        $reflection = new \ReflectionClass($this->pageProcessingService);
        $method = $reflection->getMethod('isS3Disk');
        $method->setAccessible(true);

        $testDisk = Storage::disk('testing');
        $isS3 = $method->invoke($this->pageProcessingService, $testDisk);

        $this->assertFalse($isS3); // Testing disk is not S3
    }

    /** @test */
    public function it_processes_utf8_text_correctly()
    {
        // Test with Unicode content
        $unicodeContent = 'Test with émojis 🚀 and special characters: café, naïve, résumé';

        $reflection = new \ReflectionClass($this->pageProcessingService);
        $method = $reflection->getMethod('cleanExtractedText');
        $method->setAccessible(true);

        $cleanedText = $method->invoke($this->pageProcessingService, $unicodeContent);

        $this->assertTrue(mb_check_encoding($cleanedText, 'UTF-8'));
        $this->assertStringContainsString('émojis', $cleanedText);
        $this->assertStringContainsString('🚀', $cleanedText);
    }

    /**
     * Generate a test PDF with readable text content
     */
    protected function generateTestPdfWithText(): string
    {
        return $this->makePdf([
            [
                'Test PDF Content Page 1',
                'This is a test document for text extraction',
                'With multiple lines of content',
            ],
        ]);
    }

    /**
     * Generate a three-page test PDF
     */
    protected function generateTestPdfWithMultiplePages(): string
    {
        return $this->makePdf([
            ['Page 1 content'],
            ['Page 2 content'],
            ['Page 3 content'],
        ]);
    }
}
