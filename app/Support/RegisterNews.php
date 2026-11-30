<?php

namespace App\Support;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class RegisterNews
{
    private const FEEDS = [
        'Doncaster and Sheffield' => 'england/south_yorkshire',
        'England' => 'england',
        'UK' => 'uk',
        'World' => 'world',
        'Business' => 'business',
    ];

    public static function suggestions(): array
    {
        return Cache::remember('register-news-v1', now()->addMinutes(20), function (): array {
            $feeds = Http::pool(fn (Pool $pool) => array_map(
                fn ($region, $path) => $pool->as($region)->connectTimeout(4)->timeout(8)->withoutRedirecting()->get('https://feeds.bbci.co.uk/news/'.$path.'/rss.xml'),
                array_keys(self::FEEDS), self::FEEDS
            ));
            $result = ['apprenticeship' => [], 'wider' => []];
            $seen = [];
            foreach (self::FEEDS as $region => $path) {
                $response = $feeds[$region] ?? null;
                if (! $response instanceof Response || ! $response->successful()) {
                    continue;
                }
                foreach (self::extract($response->body(), $region) as $article) {
                    if (isset($seen[$article['url']])) {
                        continue;
                    }
                    $seen[$article['url']] = true;
                    $group = preg_match('/\b(apprentice\w*|training|skills?|workplace|mechanic\w*|automotive|vehicles?|manufactur\w*|motoring|hauliers?|garages?|car industry)\b/i',
                        $article['title'].' '.$article['description']) === 1 ? 'apprenticeship' : 'wider';
                    if (count($result[$group]) < 5) {
                        unset($article['description']);
                        $result[$group][] = $article;
                    }
                }
            }

            return $result;
        });
    }

    private static function extract(string $body, string $region): array
    {
        if (strlen($body) > 500000 || stripos($body, '<!DOCTYPE') !== false) {
            return [];
        }
        $feed = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($feed === false || ! isset($feed->channel->item)) {
            return [];
        }

        $articles = [];
        foreach ($feed->channel->item as $item) {
            $title = trim(strip_tags((string) $item->title));
            $url = parse_url((string) $item->link);
            if ($title === '' || strlen($title) > 240 || ! in_array($url['scheme'] ?? '', ['http', 'https'], true)
                || ! in_array($url['host'] ?? '', ['www.bbc.co.uk', 'www.bbc.com', 'bbc.co.uk', 'bbc.com'], true)
                || ! str_starts_with($url['path'] ?? '', '/news/')) {
                continue;
            }
            try {
                $date = filled((string) $item->pubDate) ? Carbon::parse((string) $item->pubDate) : null;
            } catch (\Carbon\Exceptions\InvalidFormatException) {
                continue;
            }
            if ($date === null || $date->lt(now()->subDays(30)) || $date->gt(now()->addMinutes(5))) {
                continue;
            }
            $articles[] = [
                'title' => $title,
                'description' => trim(strip_tags((string) $item->description)),
                'url' => 'https://'.$url['host'].$url['path'],
                'source' => 'BBC News',
                'region' => $region,
                'date' => $date->toDateString(),
            ];
        }

        return $articles;
    }
}
