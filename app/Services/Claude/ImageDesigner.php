<?php

namespace App\Services\Claude;

use Closure;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Str;

/**
 * Designs social media images with Claude. Claude draws them as SVG, and the browser turns the chosen one into a JPEG.
 */
class ImageDesigner
{
    /**
     * Width and height in pixels. Instagram accepts feed images from 4:5 to 1.91:1.
     */
    public const FORMATS = [
        'square' => ['label' => 'Square (1080 × 1080)', 'width' => 1080, 'height' => 1080],
        'portrait' => ['label' => 'Portrait (1080 × 1350)', 'width' => 1080, 'height' => 1350],
        'landscape' => ['label' => 'Landscape (1200 × 630)', 'width' => 1200, 'height' => 630],
    ];

    /**
     * One design per style, so the team has a real choice.
     */
    public const STYLES = [
        'poster' => ['label' => 'Poster', 'description' => 'A bold typographic poster: one short, strong headline in very large type, one or two simple graphic elements and a dark or strongly coloured background.'],
        'illustration' => ['label' => 'Illustration', 'description' => 'A flat illustration built from simple shapes that shows the subject and fills most of the image, with a short headline and a bright, colourful background.'],
        'infographic' => ['label' => 'Infographic', 'description' => 'A clean infographic: a short headline and two to four points or figures from the brief, each with a simple icon or bar, on a light background.'],
    ];

    public const MAX_SVG_LENGTH = 100000;

    private const FORBIDDEN_ELEMENTS = ['script', 'foreignObject', 'image', 'iframe', 'object', 'embed', 'audio', 'video', 'a', 'animate', 'animateMotion', 'animateTransform', 'set'];

    private const INSTRUCTIONS = <<<'TEXT'
        You design social media images for the marketing team of an Indonesian company group. You draw each image as one SVG, and the team publishes it as it is.

        Content
        - Put little text on the image: a headline and at most a few short lines, in the language of the brief. The caption tells the rest.
        - Use only the facts in the brief and the caption. Never invent a price, date, figure, contact or source. When you show a figure, name its source in small text if the brief gives one.
        - Wishes about the look, such as colours or mood, guide the design. Never write them on the image.
        - Do not draw logos, brand marks or real people, and leave no placeholders.

        Drawing
        - Draw with shapes, paths, gradients and text only. No raster images, scripts, foreignObject, animation, links or external files.
        - Use single quotes for all attributes. Keep the SVG under 9,000 characters, so prefer a few well-placed shapes over many small ones.
        - Fill the whole image with a background, and choose three to five colours that work together. Colours named in the brief come before the background in the style.
        - Use only these fonts: Arial, Georgia, Verdana, Trebuchet MS, Segoe UI. People read the image on a phone, so write at least 40 units high. Only a source may be smaller, down to 30.
        - Do not use emojis. Draw a simple icon instead.

        Text fit
        - SVG text does not wrap. Break lines yourself with one tspan per line, each with its own x and dy.
        - One character is about 0.55 times the font size wide, and 0.62 times in bold or capitals. Work out the width of every line and keep it inside the margins. When a line is too long, break it or make it smaller.
        - Keep all text at least 80 units from every edge, and keep text, icons and shapes from overlapping by accident.
        TEXT;

    public function __construct(private readonly ClaudeAssistant $assistant) {}

    /**
     * @param  (Closure(string): void)|null  $onDraft  Receives the unfinished SVG while Claude draws.
     */
    public function design(string $brief, ?string $caption, string $format, string $style, ?Closure $onDraft = null): string
    {
        return $this->draw(implode("\n\n", array_filter([
            'Design one image for the post below.',
            '<style>'.self::STYLES[$style]['description'].'</style>',
            "<brief>\n{$brief}\n</brief>",
            filled($caption) ? "<caption>\n{$caption}\n</caption>" : null,
        ])), $format, $onDraft);
    }

    /**
     * @param  (Closure(string): void)|null  $onDraft
     */
    public function revise(string $svg, string $revisionRequest, ?string $brief, string $format, ?Closure $onDraft = null): string
    {
        return $this->draw(implode("\n\n", array_filter([
            'Revise the image below as the team asks. Change what the request is about and keep the rest of the design as it is.',
            filled($brief) ? "<brief>\n{$brief}\n</brief>" : null,
            "<image>\n{$svg}\n</image>",
            "<revision_request>\n{$revisionRequest}\n</revision_request>",
        ])), $format, $onDraft);
    }

    private function draw(string $prompt, string $format, ?Closure $onDraft): string
    {
        ['width' => $width, 'height' => $height] = self::FORMATS[$format];

        $answer = $this->assistant->ask(
            self::INSTRUCTIONS,
            "{$prompt}\n\nThe image is {$width} units wide and {$height} units high. Start with <svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 {$width} {$height}'>.",
            ['svg' => ['type' => 'string', 'description' => 'The complete SVG document, ready to publish.']],
            $onDraft === null ? null : fn (string $json) => $onDraft(UnfinishedAnswer::text($json, 'svg')),
        );

        return $this->clean(is_string($answer['svg'] ?? null) ? $answer['svg'] : '', $width, $height);
    }

    /**
     * The SVG with its real size and without anything that could run code or load another file.
     */
    private function clean(string $svg, int $width, int $height): string
    {
        $document = new DOMDocument;

        if (
            strlen($svg) > self::MAX_SVG_LENGTH
            || Str::contains($svg, '<!DOCTYPE', ignoreCase: true)
            || $svg === ''
            || ! $document->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $document->documentElement?->localName !== 'svg'
        ) {
            throw ClaudeException::unreadableImage();
        }

        foreach (iterator_to_array((new DOMXPath($document))->query('//*')) as $element) {
            if (in_array($element->localName, self::FORBIDDEN_ELEMENTS, true) || $this->loadsAnotherFile($element->localName === 'style' ? $element->textContent : '')) {
                $element->parentNode?->removeChild($element);

                continue;
            }

            $this->cleanAttributes($element);
        }

        $document->documentElement->setAttribute('width', (string) $width);
        $document->documentElement->setAttribute('height', (string) $height);
        $document->documentElement->setAttribute('viewBox', "0 0 {$width} {$height}");

        return (string) $document->saveXML($document->documentElement);
    }

    private function cleanAttributes(DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $isEventHandler = Str::startsWith(Str::lower($attribute->localName), 'on');
            $isOutsideLink = $attribute->localName === 'href' && ! Str::startsWith(trim($attribute->value), '#');

            if ($isEventHandler || $isOutsideLink || $this->loadsAnotherFile($attribute->value)) {
                $element->removeAttributeNode($attribute);
            }
        }
    }

    private function loadsAnotherFile(string $css): bool
    {
        return preg_match('/@import|url\(\s*[\'"]?\s*(?!#)[^\s\'")]/i', $css) === 1;
    }
}
