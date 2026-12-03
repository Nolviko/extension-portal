<?php

declare(strict_types=1);

namespace NolvikoExt\Portal;

use RuntimeException;
use Throwable;

/** The settings (2026-12-03) in one JSON file in the extension's private storage, read without the database. */
final class Settings
{
    public const LAYOUTS = ['forums', 'portal', 'blog'];

    public const MAX_FORUMS = 50;

    /** @var array{layout: string, heading: string, forums: list<int>, count: int, sidebar: bool}|null */
    private ?array $data = null;

    public function __construct(private readonly string $directory)
    {
    }

    /** @return array{layout: string, heading: string, forums: list<int>, count: int, sidebar: bool} */
    public function data(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }
        try {
            $file = $this->directory . '/settings.json';
            $raw = is_file($file) && !is_link($file) ? json_decode((string) file_get_contents($file), true, 4) : null;
        } catch (Throwable) {
            $raw = null;
        }

        return $this->data = self::clean(is_array($raw) ? $raw : ['sidebar' => true]);
    }

    /** The home page is ours only with a layout and at least one forum to take articles from. */
    public function active(): bool
    {
        return $this->data()['layout'] !== 'forums' && $this->data()['forums'] !== [];
    }

    /** @param array<string, mixed> $input The submitted form. */
    public function save(array $input): void
    {
        $data = self::clean([
            'layout' => $input['layout'] ?? null,
            'heading' => $input['heading'] ?? null,
            'forums' => $input['forums'] ?? [],
            'count' => is_string($input['count'] ?? null) ? (int) $input['count'] : 10,
            'sidebar' => ($input['sidebar'] ?? null) === '1',
        ]);
        $file = $this->directory . '/settings.json';
        $temporary = $file . '.' . bin2hex(random_bytes(6));
        if (
            @file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX) === false
            || !@chmod($temporary, 0600) || !@rename($temporary, $file)
        ) {
            @unlink($temporary);
            throw new RuntimeException('settings_unwritable');
        }
        $this->data = $data;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{layout: string, heading: string, forums: list<int>, count: int, sidebar: bool}
     */
    private static function clean(array $raw): array
    {
        $forums = [];
        foreach (is_array($raw['forums'] ?? null) ? $raw['forums'] : [] as $forum) {
            if (is_scalar($forum) && preg_match('/^[1-9][0-9]{0,17}$/D', (string) $forum) === 1) {
                $forums[(int) $forum] = (int) $forum;
            }
        }
        $layout = $raw['layout'] ?? null;
        $heading = is_string($raw['heading'] ?? null) ? mb_scrub($raw['heading']) : '';

        return [
            'layout' => in_array($layout, self::LAYOUTS, true) ? $layout : 'forums',
            'heading' => mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]/', '', $heading)), 0, 100),
            'forums' => array_slice(array_values($forums), 0, self::MAX_FORUMS),
            'count' => max(3, min(30, is_int($raw['count'] ?? null) ? $raw['count'] : 10)),
            'sidebar' => ($raw['sidebar'] ?? null) === true,
        ];
    }
}
