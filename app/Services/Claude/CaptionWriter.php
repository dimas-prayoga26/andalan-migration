<?php

namespace App\Services\Claude;

use App\Models\SocialMediaAccount;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Writes social media captions with Claude: three options for a brief, and revisions of one chosen option.
 */
class CaptionWriter
{
    public const OPTION_COUNT = 3;

    /**
     * Longest caption the Create Post form accepts.
     */
    public const MAX_CAPTION_LENGTH = 5000;

    /**
     * Caption limits in characters of the platforms that allow less than the form does.
     */
    private const PLATFORM_LIMITS = [
        SocialMediaAccount::PLATFORM_X => 280,
        SocialMediaAccount::PLATFORM_THREADS => 500,
        SocialMediaAccount::PLATFORM_INSTAGRAM => 2200,
        SocialMediaAccount::PLATFORM_TIKTOK => 2200,
        SocialMediaAccount::PLATFORM_LINKEDIN => 3000,
    ];

    private const INSTRUCTIONS = <<<'TEXT'
        You write social media captions for the marketing team of an Indonesian company group. The team reads your captions in its CMS, picks one and publishes it as it is.

        - Write in the language of the brief, in natural wording that a local social media manager would use.
        - Use only the facts in the brief. When a price, date, place, contact or claim is missing, write around it. Never invent it and never leave a placeholder to fill in.
        - Open with a line that gives people a reason to keep reading, and end with a clear next step when the brief has one.
        - Use emojis and hashtags the way the target platforms do, and leave them out when the brief asks for that.
        - Write plain text with line breaks. The platforms show Markdown symbols as they are, so do not use them.
        TEXT;

    public function __construct(private readonly ClaudeAssistant $assistant) {}

    /**
     * Three captions for the brief, each with a different angle.
     *
     * @param  Collection<int, SocialMediaAccount>  $accounts
     * @param  (Closure(list<array{angle: string, caption: string, is_done: bool}>): void)|null  $onDraft  Receives the unfinished options while Claude writes.
     * @return list<array{angle: string, caption: string}>
     */
    public function options(string $brief, Collection $accounts, ?Closure $onDraft = null): array
    {
        $optionSchema = [
            'type' => 'object',
            'properties' => [
                'angle' => ['type' => 'string', 'description' => 'The approach of this caption in two to five words, in the language of the brief.'],
                'caption' => ['type' => 'string', 'description' => 'The complete caption, ready to publish.'],
            ],
            'required' => ['angle', 'caption'],
            'additionalProperties' => false,
        ];
        $optionKeys = array_map(fn (int $number): string => "option_{$number}", range(1, self::OPTION_COUNT));

        $answer = $this->assistant->ask(
            self::INSTRUCTIONS,
            implode("\n\n", [
                'Write three captions for the post below. Give each one a clearly different angle, so the team has a real choice.',
                $this->targetSection($accounts),
                "<brief>\n{$brief}\n</brief>",
            ]),
            array_fill_keys($optionKeys, $optionSchema),
            $onDraft === null ? null : fn (string $json) => $onDraft($this->optionDrafts($json)),
        );

        return array_map(function (string $key) use ($answer): array {
            $option = is_array($answer[$key] ?? null) ? $answer[$key] : [];

            return [
                'angle' => Str::limit($this->text($option, 'angle'), 80),
                'caption' => $this->caption($option),
            ];
        }, $optionKeys);
    }

    /**
     * One caption rewritten to follow the revision request.
     *
     * @param  Collection<int, SocialMediaAccount>  $accounts
     * @param  (Closure(string): void)|null  $onDraft  Receives the unfinished caption while Claude writes.
     */
    public function revise(string $caption, string $revisionRequest, ?string $brief, Collection $accounts, ?Closure $onDraft = null): string
    {
        $answer = $this->assistant->ask(
            self::INSTRUCTIONS,
            implode("\n\n", array_filter([
                'Revise the caption below as the team asks. Change what the request is about and keep the rest of the caption as it is.',
                $this->targetSection($accounts),
                filled($brief) ? "<brief>\n{$brief}\n</brief>" : null,
                "<caption>\n{$caption}\n</caption>",
                "<revision_request>\n{$revisionRequest}\n</revision_request>",
            ])),
            ['caption' => ['type' => 'string', 'description' => 'The complete revised caption, ready to publish.']],
            $onDraft === null ? null : fn (string $json) => $onDraft(UnfinishedAnswer::text($json, 'caption')),
        );

        return $this->caption($answer);
    }

    /**
     * What the three options look like while Claude is still writing them.
     *
     * @return list<array{angle: string, caption: string, is_done: bool}>
     */
    private function optionDrafts(string $json): array
    {
        $drafts = array_fill(0, self::OPTION_COUNT, ['angle' => '', 'caption' => '', 'is_done' => false]);
        $optionIndex = -1;

        foreach (UnfinishedAnswer::fields($json) as $field) {
            if (preg_match('/^option_(\d)$/', $field['name'], $match) === 1) {
                $optionIndex = (int) $match[1] - 1;
            } elseif (isset($drafts[$optionIndex][$field['name']])) {
                $drafts[$optionIndex][$field['name']] = (string) $field['text'];
                $drafts[$optionIndex]['is_done'] = $field['name'] === 'caption' && $field['isComplete'];
            }
        }

        return $drafts;
    }

    /**
     * Where the caption will be published, with the strictest limit of the chosen platforms.
     *
     * @param  Collection<int, SocialMediaAccount>  $accounts
     */
    private function targetSection(Collection $accounts): string
    {
        $platformOptions = SocialMediaAccount::platformOptions();
        $limit = $accounts
            ->map(fn (SocialMediaAccount $account): int => self::PLATFORM_LIMITS[$account->platform] ?? self::MAX_CAPTION_LENGTH)
            ->min() ?? self::MAX_CAPTION_LENGTH;
        $targets = $accounts
            ->map(fn (SocialMediaAccount $account): string => "- {$account->account_name} ({$account->company?->name}) on ".($platformOptions[$account->platform]['label'] ?? $account->platform))
            ->whenEmpty(fn (Collection $targets): Collection => $targets->push('- Not chosen yet. Write captions that suit Instagram and Facebook.'))
            ->implode("\n");

        return "<target_accounts>\n{$targets}\n</target_accounts>\n\nKeep every caption under {$limit} characters, including hashtags. The same caption goes to every target account.";
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function caption(array $answer): string
    {
        $caption = $this->text($answer, 'caption');

        if ($caption === '' || mb_strlen($caption) > self::MAX_CAPTION_LENGTH) {
            throw ClaudeException::unexpectedResponse();
        }

        return $caption;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function text(array $values, string $key): string
    {
        return is_string($values[$key] ?? null) ? trim($values[$key]) : '';
    }
}
