<?php

namespace Shakewellagency\LaravelPdfViewer\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Shakewellagency\LaravelPdfViewer\Models\PdfDocumentPage;
use Shakewellagency\LaravelPdfViewer\Models\PdfDocument;
use Shakewellagency\LaravelPdfViewer\Models\PdfPageContent;

class PdfDocumentPageFactory extends Factory
{
    protected $model = PdfDocumentPage::class;

    /**
     * Page numbers must be unique per document, so random ones collide when
     * several pages are created for the same document.
     */
    private static int $pageNumber = 0;

    public function definition(): array
    {
        return [
            'pdf_document_id' => PdfDocument::factory(),
            'page_number' => ++self::$pageNumber,
            'page_file_path' => 'pdf-pages/' . $this->faker->uuid() . '/page_' . $this->faker->numberBetween(1, 100) . '.pdf',
            'thumbnail_path' => 'thumbnails/' . $this->faker->uuid() . '/page-' . $this->faker->randomNumber() . '.jpg',
            'status' => $this->faker->randomElement(['pending', 'processing', 'completed', 'failed']),
            'processing_error' => $this->faker->optional(0.1)->sentence(),
            'is_parsed' => $this->faker->boolean(80),
        ];
    }

    public function pending(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'pending',
            'page_file_path' => null,
            'thumbnail_path' => null,
            'processing_error' => null,
            'is_parsed' => false,
        ]);
    }

    public function processing(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'processing',
            'page_file_path' => null,
            'thumbnail_path' => null,
            'processing_error' => null,
            'is_parsed' => false,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'completed',
            'processing_error' => null,
            'is_parsed' => true,
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'failed',
            'page_file_path' => null,
            'thumbnail_path' => null,
            'processing_error' => 'Failed to extract text from page',
            'is_parsed' => false,
        ]);
    }

    /**
     * Store text for the page in pdf_page_content. Null stores no content row.
     */
    public function withContent(?string $content): static
    {
        return $this->afterCreating(function (PdfDocumentPage $page) use ($content) {
            if ($content !== null) {
                PdfPageContent::createOrUpdateForPage($page, $content);
            }
        });
    }

    public function aviation(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_parsed' => true,
        ])->afterCreating(function (PdfDocumentPage $page) {
            // Metadata lives in pdf_page_metadata since the JSON column was dropped
            $page->setMetadata('word_count', $this->faker->numberBetween(100, 800));
        });
    }

}