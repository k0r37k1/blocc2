<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Folder;
use Blocc\Core\Hooks;
use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Core\Session;
use Blocc\Modules\Comments\CommentModule;
use Blocc\Modules\Comments\CommentStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../modules/comments/CommentStore.php';
require_once __DIR__ . '/../modules/comments/CommentModule.php';

final class CommentsTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private string $root;
    private Hooks $hooks;
    private CommentStore $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/blocc2-comments-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/config', 0o777, true);
        mkdir($this->root . '/storage/cache/pages', 0o777, true);
        copy(__DIR__ . '/../config/site.php', $this->root . '/config/site.php');
        file_put_contents($this->root . '/config/local.php', "<?php return ['title' => 'Kopfsalat'];");
        $this->post('hallo');
        $this->post('entwurf', "draft: true\n");
        $this->store = new CommentStore($this->root . '/content/comments');
        $this->store->saveSettings(enabled: true, moderated: true);
        $this->hooks = new Hooks(fn(string $m) => $this->fail($m));
        new CommentModule($this->root)->register($this->hooks);
    }

    protected function tearDown(): void
    {
        Folder::remove($this->root);
    }

    private function post(string $slug, string $front = ''): void
    {
        mkdir("$this->root/content/posts/$slug", 0o777, true);
        file_put_contents("$this->root/content/posts/$slug/post.md", "---\ntitle: Titel $slug\ndate: 2026-01-01\n$front---\nText");
    }

    /** @param array<string, string> $fields */
    private function send(array $fields = [], string $ip = '1.1.1.1', int $now = self::NOW): Response
    {
        $fields += ['slug' => 'hallo', 'name' => 'Kim', 'text' => 'Schöner Beitrag!', 'json' => '1'];

        return $this->hooks->submit('/comments', new Request('POST', '/comments', $fields, $ip, $now, new Session())) ?? $this->fail('keine Antwort');
    }

    /** @return array<string, mixed> */
    private function json(Response $r): array
    {
        return json_decode($r->body, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $post */
    private function admin(array $post = []): string|Response
    {
        return $this->hooks->page('comments', new Request($post === [] ? 'GET' : 'POST', '/admin/modules/comments', $post, '', self::NOW, new Session()), 'TOKEN') ?? $this->fail('keine Seite');
    }

    private function html(string $slug = 'hallo'): string
    {
        return $this->hooks->apply('post_after', '', $slug);
    }

    public function testCommentsAreOffAndModeratedUntilTheOwnerDecidesOtherwise(): void
    {
        $this->assertSame(['enabled' => false, 'moderated' => true], new CommentStore($this->root . '/neu')->settings());
    }

    public function testSwitchedOffThereIsNeitherAFormNorAWayToSend(): void
    {
        $this->store->add('hallo', 'Kim', 'Da', '', true, false, self::NOW);
        $this->store->saveSettings(enabled: false, moderated: true);

        $this->assertSame('', $this->html());
        $this->assertSame(404, $this->send()->status);
        $this->assertCount(1, $this->store->of('hallo'), 'Abschalten löscht nichts');
    }

    public function testWithModerationACommentWaitsForApproval(): void
    {
        $answer = $this->send();

        $this->assertSame(200, $answer->status);
        $this->assertFalse($this->json($answer)['visible']);
        $this->assertStringNotContainsString('Schöner Beitrag!', $this->html());
        $this->assertStringContainsString('nach Freigabe', $this->html());
        $this->assertSame(1, $this->hooks->pages()['comments']['count']);

        $id = $this->store->of('hallo')[0]['id'];
        file_put_contents($this->root . '/storage/cache/pages/x.html', 'alt');
        $this->assertInstanceOf(Response::class, $this->admin(['do' => 'approve', 'slug' => 'hallo', 'id' => $id]));

        $this->assertStringContainsString('Schöner Beitrag!', $this->html());
        $this->assertFileDoesNotExist($this->root . '/storage/cache/pages/x.html', 'sonst sähe es niemand');
        $this->assertSame(0, $this->hooks->pages()['comments']['count']);
    }

    public function testWithoutModerationACommentIsPublicAtOnce(): void
    {
        $this->store->saveSettings(enabled: true, moderated: false);
        file_put_contents($this->root . '/storage/cache/pages/x.html', 'alt');

        $this->assertTrue($this->json($this->send())['visible']);

        $this->assertStringContainsString('Schöner Beitrag!', $this->html());
        $this->assertStringNotContainsString('nach Freigabe', $this->html());
        $this->assertFileDoesNotExist($this->root . '/storage/cache/pages/x.html');
    }

    public function testVisitorInputIsEscapedEverywhere(): void
    {
        $this->store->saveSettings(enabled: true, moderated: false);
        $this->send(['name' => '<b>x</b>"', 'text' => '<script>alert(1)</script>']);

        foreach ([$this->html(), (string) $this->admin()] as $html) {
            $this->assertStringNotContainsString('<script>alert', $html);
            $this->assertStringNotContainsString('<b>x', $html);
            $this->assertStringContainsString('&lt;script&gt;alert(1)', $html);
        }
    }

    /** @param array<string, string> $fields */
    #[DataProvider('invalid')]
    public function testInvalidInputIsRejectedWithAReason(array $fields, int $status): void
    {
        $answer = $this->send($fields);

        $this->assertSame($status, $answer->status);
        $this->assertNotSame('', $this->json($answer)['message']);
        $this->assertSame([], $this->store->of('hallo'));
    }

    /** @return array<string, array{array<string, string>, int}> */
    public static function invalid(): array
    {
        return [
            'ohne Namen' => [['name' => ' '], 422],
            'Name zu lang' => [['name' => str_repeat('ä', 51)], 422],
            'nur unsichtbare Zeichen im Namen' => [['name' => "\u{202E}\u{0007}"], 422],
            'Text zu kurz' => [['text' => 'ab'], 422],
            'Text zu lang' => [['text' => str_repeat('ä', 2001)], 422],
            'kein UTF-8' => [['text' => "abc\xff"], 422],
            'zu viele Links' => [['text' => 'http://a.de https://b.de HTTP://c.de'], 422],
            'Website mit Skript' => [['website' => 'javascript:alert(1)'], 422],
            'Website ohne Domain' => [['website' => 'https://'], 422],
            'Website zu lang' => [['website' => 'https://a.de/' . str_repeat('a', 200)], 422],
            'unbekannter Beitrag' => [['slug' => 'gibt-es-nicht'], 404],
            'Entwurf' => [['slug' => 'entwurf'], 404],
            'Pfad statt Slug' => [['slug' => '../posts/hallo'], 404],
        ];
    }

    public function testBotsThatFillTheHiddenFieldThinkItWorked(): void
    {
        $answer = $this->send(['fax' => '123']);

        $this->assertSame(200, $answer->status);
        $this->assertSame([], $this->store->of('hallo'));
    }

    public function testTheWebsiteLinksTheNameAndDeletingRemovesIt(): void
    {
        $this->store->saveSettings(enabled: true, moderated: false);
        $this->send(['website' => 'kim.example/über?a=1&b="2']);

        $html = $this->html();
        $this->assertMatchesRegularExpression('#<a href="https://kim\.example/über\?a=1&amp;b=&quot;2" rel="nofollow ugc noopener"[^>]*>Kim</a>#', $html);

        $id = $this->store->of('hallo')[0]['id'];
        $this->store->add('hallo', 'B', 'Antwort', $id, true, false, 2);
        $this->store->delete('hallo', $id);
        $this->assertStringNotContainsString('kim', (string) file_get_contents($this->root . '/content/comments/hallo.json'));
    }

    public function testMailAddressesAreNeitherAskedForNorStored(): void
    {
        $this->assertStringNotContainsString('name="email"', $this->html());
        $this->assertSame(200, $this->send(['email' => 'kim@example.org', 'website' => ''])->status);
        $this->assertStringNotContainsString('kim@example.org', (string) file_get_contents($this->root . '/content/comments/hallo.json'));
        $this->assertStringNotContainsString('forget-emails', (string) $this->admin());
    }

    public function testStoredMailAddressesStayUntilTheOwnerDeletesThem(): void
    {
        $this->store->add('hallo', 'Kim', 'Alter Kommentar', '', true, false, self::NOW, ['email' => 'kim@example.org', 'website' => 'https://kim.example']);
        $this->assertStringContainsString('mailto:kim@example.org', (string) $this->admin());
        $this->assertStringContainsString('forget-emails', (string) $this->admin());

        $this->admin(['do' => 'forget-emails']);
        $this->assertArrayNotHasKey('email', $this->store->of('hallo')[0]);
        $this->assertSame(['Alter Kommentar', 'https://kim.example'], [$this->store->of('hallo')[0]['text'], $this->store->of('hallo')[0]['website'] ?? '']);
        $this->assertStringNotContainsString('forget-emails', (string) $this->admin());
    }

    public function testThreeCommentsInTenMinutesPerConnection(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(200, $this->send()->status);
        }
        $this->assertSame(429, $this->send()->status);
        $this->assertSame(200, $this->send(ip: '2.2.2.2')->status);
        $this->assertSame(200, $this->send(now: self::NOW + 601)->status);
    }

    public function testNoAddressOfTheVisitorIsStored(): void
    {
        $this->send(ip: '203.0.113.77');

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $this->assertStringNotContainsString('203.0.113.77', (string) file_get_contents((string) $file));
        }
    }

    public function testNewestCommentsComeFirstRepliesBelowInOrder(): void
    {
        $a = $this->store->add('hallo', 'A', 'eins', '', true, false, 1)['id'];
        $this->store->add('hallo', 'B', 'zwei', '', true, false, 2);
        $this->store->add('hallo', 'C', 'drei', $a, true, false, 3);
        $reply = $this->store->add('hallo', 'D', 'vier', $a, true, false, 4)['id'];
        $this->store->add('hallo', 'E', 'fünf', $a, false, false, 5);
        $this->store->add('hallo', 'F', 'sechs', $reply, true, false, 6);

        $tree = $this->store->tree('hallo');

        $this->assertSame(['F', 'B', 'A'], array_column(array_column($tree, 'comment'), 'name'), 'nur eine Ebene: Antwort auf eine Antwort steht für sich');
        $this->assertSame(['C', 'D'], array_column($tree[2]['replies'], 'name'));
        $this->assertStringContainsString('(5)', $this->html());
    }

    public function testVisitorsCanChangeAndDeleteTheirOwnCommentForAnHour(): void
    {
        $this->store->saveSettings(enabled: true, moderated: false);
        ['id' => $id, 'token' => $token] = $this->json($this->send());

        $this->assertSame(403, $this->send(['do' => 'edit', 'id' => $id, 'token' => 'falsch', 'text' => 'gekapert'])->status);
        $this->assertSame(403, $this->send(['do' => 'delete', 'id' => $id, 'token' => ''])->status);
        $this->assertSame(403, $this->send(['do' => 'edit', 'id' => $id, 'token' => $token, 'text' => 'zu spät'], now: self::NOW + 3601)->status);
        $this->assertSame(422, $this->send(['do' => 'edit', 'id' => $id, 'token' => $token, 'text' => 'x'])->status);
        $this->assertSame('Schöner Beitrag!', $this->store->of('hallo')[0]['text']);

        $this->assertSame(200, $this->send(['do' => 'edit', 'id' => $id, 'token' => $token, 'text' => 'Geändert'])->status);
        $this->assertSame('Geändert', $this->store->of('hallo')[0]['text']);
        $this->assertStringNotContainsString($token, (string) file_get_contents($this->root . '/content/comments/hallo.json'));

        $this->assertSame(200, $this->send(['do' => 'delete', 'id' => $id, 'token' => $token])->status);
        $this->assertSame([], $this->store->of('hallo'));
    }

    public function testAnApprovedCommentThatChangesIsModeratedAgain(): void
    {
        ['id' => $id, 'token' => $token] = $this->json($this->send());
        $this->store->approve('hallo', $id);

        $answer = $this->send(['do' => 'edit', 'id' => $id, 'token' => $token, 'text' => 'Jetzt mit Werbung']);

        $this->assertFalse($this->json($answer)['visible']);
        $this->assertStringNotContainsString('Werbung', $this->html());
    }

    public function testADeletedCommentWithRepliesLeavesOnlyAPlaceholder(): void
    {
        $a = $this->store->add('hallo', 'Kim', 'Privates', '', true, false, 1)['id'];
        $b = $this->store->add('hallo', 'Robin', 'Antwort', $a, true, false, 2)['id'];

        $this->store->delete('hallo', $a);

        $file = (string) file_get_contents($this->root . '/content/comments/hallo.json');
        $this->assertStringNotContainsString('Kim', $file);
        $this->assertStringNotContainsString('Privates', $file);
        $this->assertStringContainsString('Kommentar gelöscht', $this->html());
        $this->assertStringContainsString('Antwort', $this->html());

        $this->store->delete('hallo', $b);
        $this->assertSame([], $this->store->of('hallo'), 'der Platzhalter geht mit der letzten Antwort');
    }

    public function testTheOwnerRepliesFromTheDashboardAsAuthor(): void
    {
        $id = $this->store->add('hallo', 'Kim', 'Frage?', '', true, false, 1)['id'];
        $this->admin(['do' => 'reply', 'slug' => 'hallo', 'id' => $id, 'text' => 'Ohne Autorennamen']);
        $this->assertSame('Kopfsalat', $this->store->tree('hallo')[0]['replies'][0]['name']);
        file_put_contents($this->root . '/content/settings.json', '{"author":"Alex"}');

        $this->admin(['do' => 'reply', 'slug' => 'hallo', 'id' => $id, 'text' => 'Gerne!']);

        $reply = $this->store->tree('hallo')[0]['replies'][1];
        $this->assertSame(['Alex', 'Gerne!', true, true], [$reply['name'], $reply['text'], $reply['author'], $reply['approved']]);
        $this->assertStringContainsString('Autor', $this->html());
    }

    public function testTheOwnerSwitchesAndDeletesInTheDashboard(): void
    {
        $id = $this->store->add('hallo', 'Kim', 'Weg damit', '', false, false, 1)['id'];
        $page = (string) $this->admin();
        $this->assertStringContainsString('Titel hallo', $page);
        $this->assertStringContainsString('value="TOKEN"', $page);

        $this->admin(['do' => 'delete', 'slug' => 'hallo', 'id' => $id]);
        $this->assertSame([], $this->store->of('hallo'));

        $this->admin(['do' => 'settings', 'enabled' => '1']);
        $this->assertSame(['enabled' => true, 'moderated' => false], $this->store->settings());
        $this->admin(['do' => 'settings', 'moderated' => '1']);
        $this->assertSame(['enabled' => false, 'moderated' => true], $this->store->settings());
    }

    public function testCommentsFollowTheirPostAndDisappearWithIt(): void
    {
        $this->store->add('hallo', 'Kim', 'Bleibt', '', true, false, 1);

        $this->hooks->emit('post_moved', 'hallo', 'neu');
        $this->hooks->emit('post_deleted', 'hallo');
        $this->assertSame('Bleibt', $this->store->of('neu')[0]['text']);
        $this->assertSame([], $this->store->of('hallo'));

        $this->hooks->emit('post_deleted', 'neu');
        $this->assertSame([], glob($this->root . '/content/comments/neu*'));
    }

    public function testWithoutScriptTheVisitorIsSentBackToThePost(): void
    {
        $answer = $this->send(['json' => '']);
        $this->assertSame([303, '/blog/hallo#kommentar-gesendet'], [$answer->status, $answer->headers['Location']]);

        $this->store->saveSettings(enabled: true, moderated: false);
        $answer = $this->send(['json' => '']);
        $this->assertStringStartsWith('/blog/hallo#comment-', $answer->headers['Location']);

        $answer = $this->send(['json' => '', 'text' => '']);
        $this->assertSame([422, 'text/plain; charset=utf-8'], [$answer->status, $answer->headers['Content-Type']]);
    }

    public function testADamagedFileIsNeverOverwritten(): void
    {
        file_put_contents($this->root . '/content/comments/hallo.json', '[{"id":');

        try {
            $this->store->add('hallo', 'Kim', 'Neu', '', true, false, 1);
            $this->fail('hätte abbrechen müssen');
        } catch (\JsonException) {
        }
        $this->assertSame('[{"id":', file_get_contents($this->root . '/content/comments/hallo.json'));
    }

    public function testTheScriptComesWithTheModule(): void
    {
        $this->assertStringContainsString('src="/comments.js?v=', $this->html());
        $this->assertSame('text/javascript; charset=utf-8', $this->hooks->respond('/comments.js')?->headers['Content-Type']);
    }
}
