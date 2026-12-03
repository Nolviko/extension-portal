<?php

declare(strict_types=1);

namespace NolvikoExt\Portal\Tests;

use NolvikoExt\Portal\Articles;
use NolvikoExt\Portal\Settings;
use PHPUnit\Framework\TestCase;

final class PortalTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/src/Settings.php';
        require_once dirname(__DIR__) . '/src/Articles.php';
    }

    public function testSummaryLeavesOutSpoilersAndQuotes(): void
    {
        $html = 'Start <details class="bb-spoiler"><summary>x</summary>secret <details><summary>y</summary>inner'
            . '</details> tail</details><blockquote>quoted</blockquote> end';

        self::assertSame('Start end', Articles::summary($html));
        self::assertSame('Open', Articles::summary('Open <details><summary>x</summary>secret'));
    }

    public function testOnlyPicturesOfThisSiteAreUsed(): void
    {
        $image = static fn(string $url): string => '<img src="' . $url . '" alt="" loading="lazy" class="bb-img">';

        self::assertNull(Articles::inlineImage($image('https://evil.test/a.png'), 'https://site.test'));
        self::assertNull(Articles::inlineImage($image('//evil.test/a.png'), 'https://site.test'));
        self::assertNull(Articles::inlineImage($image('https://site.test.evil.test/a.png'), 'https://site.test'));
        self::assertNull(Articles::inlineImage('<details>' . $image('/media/1'), null));
        self::assertSame('/media/a', Articles::inlineImage($image('/media/a'), null));
        self::assertSame(
            'https://site.test/a.png',
            Articles::inlineImage(
                $image('https://evil.test/a.png') . $image('https://site.test/a.png'),
                'https://site.test',
            ),
        );
    }

    public function testSettingsAreCheckedAndInactiveWithoutForums(): void
    {
        $directory = sys_get_temp_dir() . '/portal-' . bin2hex(random_bytes(6));
        mkdir($directory);
        try {
            $settings = new Settings($directory);
            self::assertFalse($settings->active());
            $settings->save(['layout' => 'portal', 'forums' => ['x', '-1', '0'], 'count' => '999']);
            self::assertFalse($settings->active());
            $settings->save(['layout' => 'blog', 'forums' => ['3', '3', '7', ['4']], 'count' => '999']);
            $read = new Settings($directory);
            self::assertTrue($read->active());
            self::assertSame([3, 7], $read->data()['forums']);
            self::assertSame(30, $read->data()['count']);
            $settings->save(['layout' => 'evil', 'forums' => ['3']]);
            self::assertSame('forums', $settings->data()['layout']);
        } finally {
            @unlink($directory . '/settings.json');
            @rmdir($directory);
        }
    }
}
