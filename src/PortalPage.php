<?php

declare(strict_types=1);

namespace NolvikoExt\Portal;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Nolviko\Core\Http\CspNonce;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Locale\LocaleFormatter;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Settings\SiteSettings;
use Nolviko\Core\View\SafeHtml;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Permissions\Domain\ForumVisibility;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The home page as a news portal (a lead story, cards) or a blog (one article under the other). */
final class PortalPage
{
    private const STYLE = '.nv-portal{display:grid;gap:18px}.nv-news{display:grid;gap:16px;'
        . 'grid-template-columns:repeat(auto-fill,minmax(min(100%,240px),1fr))}'
        . '.nv-news .nv-lead,.nv-blog .nv-article{grid-column:1/-1}.nv-blog{display:grid;gap:20px}'
        . '.nv-article{overflow:hidden;display:flex;flex-direction:column}'
        . '.nv-article>a img{display:block;inline-size:100%;aspect-ratio:16/9;object-fit:cover}'
        . '.nv-lead>a img,.nv-blog .nv-article>a img{aspect-ratio:21/9}'
        . '.nv-text{padding:16px;display:grid;gap:8px;align-content:start}.nv-text h2{margin:0;font-size:1.1rem;'
        . 'overflow-wrap:anywhere}.nv-lead h2,.nv-blog h2{font-size:1.5rem}.nv-text p{margin:0;overflow-wrap:anywhere}';

    /** @param Closure(): Articles $articles */
    public function __construct(
        private readonly Closure $articles,
        private readonly Settings $settings,
        private readonly RequestSubject $subjects,
        private readonly ForumVisibility $visibility,
        private readonly TemplateRenderer $views,
        private readonly MessageTranslator $translator,
        private readonly Router $router,
        private readonly LocaleFormatter $formatter,
        private readonly ErrorResponder $errors,
        private readonly SiteSettings $site,
        private readonly CspNonce $nonce,
    ) {
    }

    public function respond(Request $request): Response
    {
        $raw = $request->query->all()['page'] ?? '1';
        $page = is_string($raw) && preg_match('/^[1-9][0-9]?$/D', $raw) === 1 ? (int) $raw : 0;
        if ($page < 1 || $page > Articles::MAX_PAGE) {
            return $this->errors->notFound();
        }
        $data = $this->settings->data();
        $readable = array_values($this->visibility->readable($this->subjects->of($request))->forumIds);
        $articles = ($this->articles)();
        $items = $articles->page(array_values(array_intersect($data['forums'], $readable)), $page, $data['count']);
        if ($items === [] && $page > 1) {
            return $this->errors->notFound();
        }
        $more = count($items) > $data['count'] && $page < Articles::MAX_PAGE;
        $items = array_slice($items, 0, $data['count']);
        $heading = $data['heading'] !== '' ? $data['heading'] : $this->text('heading');
        $name = trim((string) $this->site->get('site.name'));
        $latest = $data['sidebar'] ? $articles->latest($readable, 8) : [];
        $html = $this->views->render('extensions/home.twig', [
            'title' => $name !== '' ? $name : $heading,
            'heading' => $heading,
            'indexable' => $page === 1,
            'feed_url' => $this->router->generate(CoreRoutes::FEED_LATEST),
            'body' => new SafeHtml($this->body($items, $latest, $page, $more, $data['layout'])),
        ]);

        // Personal (the list depends on what the reader may read), so never in shared caches.
        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-cache',
        ]);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param list<array{id: int, slug: string, title: string}> $latest
     */
    private function body(array $items, array $latest, int $page, bool $more, string $layout): string
    {
        $html = '<style nonce="' . $this->e($this->nonce->value) . '">' . self::STYLE . '</style>';
        $main = $items === [] ? '<div class="panel empty"><p>' . $this->e($this->text('empty')) . '</p></div>' : '';
        if ($items !== []) {
            $main = '<div class="' . ($layout === 'blog' ? 'nv-blog' : 'nv-news') . '">';
            foreach ($items as $index => $item) {
                $main .= $this->article($item, $layout === 'portal' && $page === 1 && $index === 0, $layout);
            }
            $main .= '</div>';
        }
        $main = '<div class="nv-portal">' . $main . $this->pages($page, $more) . '</div>';
        if ($latest === []) {
            return $html . $main;
        }
        $list = '';
        foreach ($latest as $thread) {
            $list .= '<li><a href="' . $this->e($this->thread($thread)) . '"><bdi>' . $this->e($thread['title'])
                . '</bdi></a></li>';
        }

        return $html . '<div class="cols">' . $main . '<aside aria-labelledby="portal-latest"><h2 id="portal-latest">'
            . $this->e($this->text('latest')) . '</h2><ul class="panel list">' . $list . '</ul></aside></div>';
    }

    /** @param array<string, mixed> $item */
    private function article(array $item, bool $lead, string $layout): string
    {
        $url = $this->e($this->thread($item));
        $image = $item['image'] === null ? '' : ($item['image']['url'] ?? $this->router->generate(
            CoreRoutes::COMMUNITY_MEDIA,
            ['media' => $item['image']['media']],
        ) . ($lead || $layout === 'blog' ? '' : '?thumb=1'));
        $forum = $this->router->generate(CoreRoutes::FORUM_SHOW, ['forum' => (string) $item['forum_id']]);
        $date = new DateTimeImmutable($item['created_at'], new DateTimeZone('UTC'));
        $meta = $this->translator->translate('nolviko.portal.meta', [
            'author' => $item['author'] ?? $this->text('removed'),
            'date' => $this->formatter->date($date),
            'count' => $item['replies'],
        ]);

        return '<article class="panel nv-article' . ($lead ? ' nv-lead' : '') . '">'
            . ($image === '' ? '' : '<a href="' . $url . '" tabindex="-1" aria-hidden="true"><img src="'
                . $this->e($image) . '" alt=""' . ($lead ? '' : ' loading="lazy"') . '></a>')
            . '<div class="nv-text"><p><a class="chip" href="' . $this->e($forum) . '"><bdi>'
            . $this->e($item['forum']) . '</bdi></a></p><h2><a href="' . $url . '"><bdi>' . $this->e($item['title'])
            . '</bdi></a></h2>'
            . ($item['summary'] === '' ? '' : '<p dir="auto">' . $this->e($item['summary']) . '</p>')
            . '<p class="meta">' . $this->e($meta) . '</p>'
            . ($layout === 'blog' ? '<p><a href="' . $url . '" aria-label="' . $this->e($this->translator->translate(
                'nolviko.portal.read_title',
                ['title' => $item['title']],
            )) . '">' . $this->e($this->text('read')) . '</a></p>' : '') . '</div></article>';
    }

    private function pages(int $page, bool $more): string
    {
        $home = $this->router->generate(CoreRoutes::HOME);
        $links = ($page > 1 ? '<li><a class="btn btn-s" rel="prev" href="' . $this->e($home . ($page > 2
            ? '?page=' . ($page - 1) : '')) . '">' . $this->e($this->text('newer')) . '</a></li>' : '')
            . ($more ? '<li><a class="btn btn-s" rel="next" href="' . $this->e($home . '?page=' . ($page + 1)) . '">'
            . $this->e($this->text('older')) . '</a></li>' : '');

        return $links === '' ? '' : '<nav aria-label="' . $this->e($this->text('pages')) . '"><ul class="pagination">'
            . $links . '</ul></nav>';
    }

    /** @param array<string, mixed> $thread */
    private function thread(array $thread): string
    {
        return $this->router->generate(
            CoreRoutes::THREAD_SHOW,
            ['slug' => $thread['slug'], 'thread' => (string) $thread['id']],
        );
    }

    private function text(string $key): string
    {
        return $this->translator->translate('nolviko.portal.' . $key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
