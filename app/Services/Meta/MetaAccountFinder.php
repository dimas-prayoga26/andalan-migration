<?php

namespace App\Services\Meta;

use App\Models\SocialMediaAccount;
use Illuminate\Support\Str;

/**
 * Lists the Facebook Pages and Instagram accounts a person allowed during the Meta sign-in.
 */
class MetaAccountFinder
{
    private const MAX_PAGES_OF_RESULTS = 10;

    private const SHARED_SCOPES = ['pages_show_list', 'business_management', 'pages_read_engagement'];

    private const PLATFORM_SCOPES = [
        SocialMediaAccount::PLATFORM_FACEBOOK => ['pages_manage_posts', 'read_insights'],
        SocialMediaAccount::PLATFORM_INSTAGRAM => ['instagram_basic', 'instagram_content_publish', 'instagram_manage_insights', 'instagram_manage_contents'],
    ];

    public function __construct(private readonly MetaGraphClient $graph) {}

    /**
     * @return list<string>
     */
    public static function scopes(string $platform): array
    {
        return [...self::SHARED_SCOPES, ...self::PLATFORM_SCOPES[$platform]];
    }

    /**
     * @return list<array{external_id: string, page_id: string, name: string, username: ?string, picture: ?string, access_token: string}>
     */
    public function accounts(string $platform, string $userToken): array
    {
        $accounts = [];
        $query = [
            'fields' => 'id,name,username,access_token,picture{url},instagram_business_account{id,name,username,profile_picture_url}',
            'limit' => 100,
        ];

        for ($request = 1; $request <= self::MAX_PAGES_OF_RESULTS; $request++) {
            $response = $this->graph->get('me/accounts', $query, $userToken);

            foreach (is_array($response['data'] ?? null) ? $response['data'] : [] as $page) {
                $account = is_array($page) ? $this->account($platform, $page) : null;

                if ($account !== null) {
                    $accounts[] = $account;
                }
            }

            $after = $response['paging']['cursors']['after'] ?? null;

            if (! isset($response['paging']['next']) || ! is_string($after)) {
                break;
            }

            $query['after'] = $after;
        }

        return $accounts;
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array{external_id: string, page_id: string, name: string, username: ?string, picture: ?string, access_token: string}|null
     */
    private function account(string $platform, array $page): ?array
    {
        $pageId = $this->text($page['id'] ?? null);
        $token = $this->text($page['access_token'] ?? null);
        $profile = $platform === SocialMediaAccount::PLATFORM_INSTAGRAM ? ($page['instagram_business_account'] ?? null) : $page;
        $externalId = is_array($profile) ? $this->text($profile['id'] ?? null) : null;

        if ($pageId === null || $token === null || $externalId === null) {
            return null;
        }

        $username = $this->text($profile['username'] ?? null);
        $picture = $this->text($profile['profile_picture_url'] ?? $profile['picture']['data']['url'] ?? null);

        return [
            'external_id' => $externalId,
            'page_id' => $pageId,
            'name' => Str::limit($this->text($profile['name'] ?? null) ?? $username ?? $externalId, 250, ''),
            'username' => $username,
            'picture' => $picture !== null && Str::startsWith($picture, 'https://') ? $picture : null,
            'access_token' => $token,
        ];
    }

    private function text(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
