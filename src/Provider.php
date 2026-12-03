<?php

declare(strict_types=1);

/*
 * Nolviko Portal and blog extension (2026-12-03, PLG-12): the home page as a news portal or a blog made of the threads
 * of chosen forums; the board index moves to /forums/ (extension API 1.5.0, homePage()).
 */

use Doctrine\DBAL\Connection;
use NolvikoExt\Portal\AdminHandler;
use NolvikoExt\Portal\Articles;
use NolvikoExt\Portal\PortalPage;
use NolvikoExt\Portal\Settings;
use Nolviko\Core\Container\Lazy;
use Nolviko\Core\Extensions\ExtensionContext;
use Nolviko\Core\Extensions\ExtensionProvider;
use Nolviko\Core\Http\CspNonce;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Locale\LocaleFormatter;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\RouteDefinition;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Session\Session;
use Nolviko\Core\Settings\EffectivePostingRules;
use Nolviko\Core\Settings\SiteSettings;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Admin\Http\AdminSession;
use Nolviko\Modules\Admin\Infrastructure\DbalAdminAudit;
use Nolviko\Modules\Editor\Domain\BbcodeRenderer;
use Nolviko\Modules\Forums\Domain\ForumRepository;
use Nolviko\Modules\Permissions\Domain\ForumVisibility;
use Nolviko\Modules\Permissions\Domain\PermissionDefinition;
use Nolviko\Modules\Permissions\Domain\PermissionType;
use Nolviko\Modules\Seo\Domain\SiteUrl;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__ . '/Settings.php';
require_once __DIR__ . '/Articles.php';
require_once __DIR__ . '/PortalPage.php';
require_once __DIR__ . '/AdminHandler.php';

return new class implements ExtensionProvider {
    public function register(ExtensionContext $context): void
    {
        $directory = $context->storage();
        $settings = new Settings($directory);
        if ($settings->active()) {
            $this->home($context, $settings);
        }

        $context->permission(new PermissionDefinition('nolviko.portal.manage', PermissionType::Bool, default: true));
        $context->route(
            new RouteDefinition(
                AdminHandler::ROUTE,
                '/ext/nolviko/portal/admin',
                ['GET', 'POST'],
                requiresHttps: true,
            ),
            'nolviko.portal.manage',
            static fn(
                MessageTranslator $translator,
                TemplateRenderer $views,
                RequestSubject $subjects,
                AdminSession $admin,
                CsrfTokens $csrf,
                Router $router,
                Session $session,
                Connection $db,
                ErrorResponder $errors,
                ForumRepository $forums,
                ForumVisibility $visibility,
            ): AdminHandler => new AdminHandler(
                $translator,
                $views,
                $subjects,
                $admin,
                $csrf,
                $router,
                $session,
                new DbalAdminAudit($db),
                $errors,
                new Settings($directory),
                $forums,
                $visibility,
            ),
            [
                MessageTranslator::class, TemplateRenderer::class, RequestSubject::class, AdminSession::class,
                CsrfTokens::class, Router::class, Session::class, Connection::class, ErrorResponder::class,
                ForumRepository::class, ForumVisibility::class,
            ],
        );
        $context->adminPage(AdminHandler::ROUTE);
    }

    private function home(ExtensionContext $context, Settings $settings): void
    {
        $context->service(
            'nolviko.portal.articles',
            static fn(Connection $db, BbcodeRenderer $renderer, SiteSettings $site, SiteUrl $url): Articles
                => new Articles($db, $renderer, EffectivePostingRules::censored($site), $url->origin()),
            [Connection::class, BbcodeRenderer::class, SiteSettings::class, SiteUrl::class],
        );
        $context->service(
            'nolviko.portal.page',
            static fn(
                Closure $articles,
                RequestSubject $subjects,
                ForumVisibility $visibility,
                TemplateRenderer $views,
                MessageTranslator $translator,
                Router $router,
                LocaleFormatter $formatter,
                ErrorResponder $errors,
                SiteSettings $site,
                CspNonce $nonce,
            ): PortalPage => new PortalPage(
                $articles,
                $settings,
                $subjects,
                $visibility,
                $views,
                $translator,
                $router,
                $formatter,
                $errors,
                $site,
                $nonce,
            ),
            [new Lazy('nolviko.portal.articles'), RequestSubject::class, ForumVisibility::class,
                TemplateRenderer::class, MessageTranslator::class, Router::class, LocaleFormatter::class,
                ErrorResponder::class, SiteSettings::class, CspNonce::class],
        );
        $context->service(
            'nolviko.portal.menu',
            static fn(Router $router, MessageTranslator $translator): Closure => static fn(array $items): array => [
                ['id' => 'portal', 'label' => $translator->translate('nolviko.portal.menu'),
                    'url' => $router->generate(CoreRoutes::HOME), 'children' => []],
                ...$items,
            ],
            [Router::class, MessageTranslator::class],
        );
        $page = $context->lazy('nolviko.portal.page');
        $menu = $context->lazy('nolviko.portal.menu');
        $context->homePage(static fn(Request $request): Response => $page()->respond($request));
        $context->menu(static fn(array $items): array => $menu()($items));
    }
};
