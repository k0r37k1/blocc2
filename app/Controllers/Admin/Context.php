<?php

declare(strict_types=1);

namespace Blocc\Controllers\Admin;

use Blocc\Core\Hooks;
use Blocc\Core\PageCache;
use Blocc\Core\Response;
use Blocc\Models\Auth;
use Blocc\Models\Backup;
use Blocc\Models\CustomCode;
use Blocc\Models\MailSettings;
use Blocc\Models\Media;
use Blocc\Models\PageRepository;
use Blocc\Models\PostRepository;
use Blocc\Models\Security;
use Blocc\Models\Settings;
use Blocc\Models\Update;
use Blocc\Views\Markdown;
use Latte\Engine;

/** Alles, was die Dashboard-Controller brauchen; einmal in public/index.php zusammengesteckt. */
final readonly class Context
{
    /** @param array{title: string, tagline: string, url: string, lang: string, per_page: int, theme: string, accent: string, accent_dark: string, footer_text: string, contact_email: string, author: string, bio: string, avatar: string, logo: string, logo_dark: string, website: string, github: string, linkedin: string, x: string, youtube: string, instagram: string, toc_min: int, related_count: int, reading_time: bool, sidebar: string, reading_width: int, font_size: int, body_font: string, show_search: bool} $site */
    public function __construct(
        public PostRepository $posts,
        public PageRepository $pages,
        public Markdown $markdown,
        public Media $media,
        public Backup $backup,
        public CustomCode $custom,
        public Auth $auth,
        public PageCache $cache,
        public Settings $settings,
        public Engine $latte,
        public array $site,
        public bool $authRequired = true,
        /** @var (\Closure(string): ?Response)|null */
        public ?\Closure $preview = null,
        public Hooks $hooks = new Hooks(),
        /** @var (\Closure(string, string, string, ?array{host: string, port: int, user: string, password: string, from: string}=): ?string)|null an, Betreff, Text, zu prüfendes Postfach; Fehlertext oder null = verschickt */
        public ?\Closure $mail = null,
        public ?Update $update = null,
        public ?MailSettings $mailbox = null,
        /** @var array<string, array{state: string, note: string, time: int}> aus Modules::overview() */
        public array $modules = [],
        public ?Security $security = null,
        /** @var (\Closure(\Closure): void)|null merkt etwas vor, das erst nach der Antwort läuft; null = sofort */
        public ?\Closure $later = null,
    ) {}
}
