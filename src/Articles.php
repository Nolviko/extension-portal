<?php

declare(strict_types=1);

namespace NolvikoExt\Portal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nolviko\Core\View\SafeHtml;
use Nolviko\Core\View\ViewExtension;
use Nolviko\Modules\Editor\Domain\BbcodeRenderer;
use Nolviko\Modules\Posts\Domain\WordCensor;

/**
 * The news articles: threads of the chosen forums, newest first, with a summary and a picture from their first post.
 * Three queries a page whatever its size (threads, first posts, pictures), one more for the latest discussions.
 */
final class Articles
{
    /** Pages end here: the list is a front page, older threads are in their forum. */
    public const MAX_PAGE = 50;

    private const VISIBLE = "t.status = 'visible' AND t.deleted_at IS NULL AND t.moved_to_thread_id IS NULL";

    /** @param list<string> $censored */
    public function __construct(
        private readonly Connection $db,
        private readonly BbcodeRenderer $renderer,
        private readonly array $censored,
        private readonly ?string $origin,
    ) {
    }

    /**
     * @param list<int> $forums The chosen forums the reader may read.
     * @return list<array{id: int, slug: string, title: string, forum_id: int, forum: string, author: ?string,
     *     replies: int, created_at: string, summary: string, image: ?array{media: ?string, url: ?string}}>
     *     One more than $count when there is another page.
     */
    public function page(array $forums, int $page, int $count): array
    {
        if ($forums === []) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT t.id, t.slug, t.title, t.forum_id, t.first_post_id, t.reply_count, t.created_at, '
                . 'f.title AS forum, u.username FROM threads t INNER JOIN forums f ON f.id = t.forum_id '
                . 'LEFT JOIN users u ON u.id = t.user_id WHERE t.forum_id IN (?) AND ' . self::VISIBLE
                . ' ORDER BY t.id DESC LIMIT ' . ($count + 1) . ' OFFSET ' . (($page - 1) * $count),
            [$forums],
            [ArrayParameterType::INTEGER],
        );
        $firsts = array_values(array_filter(array_map(
            static fn(array $row): int => (int) $row['first_post_id'],
            array_slice($rows, 0, $count),
        )));
        $posts = $this->posts($firsts);
        $media = $this->media($firsts);

        return array_map(function (array $row) use ($posts, $media): array {
            $first = (int) $row['first_post_id'];
            $html = $posts[$first] ?? '';
            $inline = isset($media[$first]) ? null : self::inlineImage($html, $this->origin);

            return [
                'id' => (int) $row['id'], 'slug' => (string) $row['slug'],
                'title' => WordCensor::text((string) $row['title'], $this->censored),
                'forum_id' => (int) $row['forum_id'], 'forum' => (string) $row['forum'],
                'author' => $row['username'] === null ? null : (string) $row['username'],
                'replies' => (int) $row['reply_count'], 'created_at' => (string) $row['created_at'],
                'summary' => WordCensor::text(self::summary($html), $this->censored),
                'image' => isset($media[$first]) || $inline !== null
                    ? ['media' => $media[$first] ?? null, 'url' => $inline] : null,
            ];
        }, $rows);
    }

    /**
     * @param list<int> $forums Forums the reader may read.
     * @return list<array{id: int, slug: string, title: string}>
     */
    public function latest(array $forums, int $count): array
    {
        $rows = $forums === [] ? [] : $this->db->fetchAllAssociative(
            'SELECT t.id, t.slug, t.title FROM threads t WHERE t.forum_id IN (?) AND ' . self::VISIBLE
                . ' ORDER BY t.last_post_at DESC, t.id DESC LIMIT ' . $count,
            [$forums],
            [ArrayParameterType::INTEGER],
        );

        return array_map(fn(array $row): array => ['id' => (int) $row['id'], 'slug' => (string) $row['slug'],
            'title' => WordCensor::text((string) $row['title'], $this->censored)], $rows);
    }

    /** Plain text of a post without spoilers, quotes, code and tables. */
    public static function summary(string $html): string
    {
        do {
            // Innermost first, so nested spoilers and quotes go as well.
            $html = (string) preg_replace(
                '~<(details|blockquote|pre|table)\b[^>]*>(?:(?!<(?:details|blockquote|pre|table)\b).)*?</\1>~is',
                ' ',
                $html,
                -1,
                $removed,
            );
        } while ($removed > 0);

        // Whatever is left of an unclosed block (a failed match) must not uncover its text.
        $html = (string) preg_replace('~<details\b.*$~is', '', $html);

        return ViewExtension::plain(new SafeHtml($html), 260);
    }

    /** The first picture in the text that is on this site (the content policy blocks others). */
    public static function inlineImage(string $html, ?string $origin): ?string
    {
        preg_match_all('~<img src="([^"]+)"[^>]*class="bb-img"~i', self::withoutSpoilers($html), $match);
        foreach ($match[1] as $source) {
            $url = html_entity_decode($source, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $local = preg_match('~^/(?![/\\\\])~', $url) === 1
                || ($origin !== null && $origin !== '' && str_starts_with($url, rtrim($origin, '/') . '/'));
            if ($local && preg_match('~[\s<>"]~', $url) !== 1) {
                return $url;
            }
        }

        return null;
    }

    private static function withoutSpoilers(string $html): string
    {
        $start = stripos($html, '<details');

        return $start === false ? $html : substr($html, 0, $start);
    }

    /**
     * @param list<int> $ids
     * @return array<int, string> Post ID => rendered HTML.
     */
    private function posts(array $ids): array
    {
        $html = [];
        $rows = $ids === [] ? [] : $this->db->fetchAllAssociative(
            "SELECT id, content FROM posts WHERE id IN (?) AND status = 'visible' AND deleted_at IS NULL",
            [$ids],
            [ArrayParameterType::INTEGER],
        );
        foreach ($rows as $row) {
            // A long article is cut first: the summary needs only its beginning.
            $html[(int) $row['id']] = $this->renderer->render(mb_substr((string) $row['content'], 0, 4000));
        }

        return $html;
    }

    /**
     * @param list<int> $ids
     * @return array<int, string> Post ID => its first picture.
     */
    private function media(array $ids): array
    {
        $media = [];
        $rows = $ids === [] ? [] : $this->db->fetchAllAssociative(
            "SELECT id, post_id FROM community_media WHERE post_id IN (?) AND deleted_at IS NULL "
                . "AND avatar_for IS NULL AND mime IN ('image/jpeg', 'image/png', 'image/webp', 'image/gif') "
                . 'AND (user_id IS NOT NULL OR imported_retained = 1) '
                . "AND (imported_visibility IS NULL OR imported_visibility = 'visible') ORDER BY created_at, id",
            [$ids],
            [ArrayParameterType::INTEGER],
        );
        foreach ($rows as $row) {
            $media[(int) $row['post_id']] ??= (string) $row['id'];
        }

        return $media;
    }
}
