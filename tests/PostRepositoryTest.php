<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Models\Post;
use Blocc\Models\PostRepository;
use PHPUnit\Framework\TestCase;

final class PostRepositoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/post.md') ?: [] as $f) {
            unlink($f);
            rmdir(dirname($f));
        }
        rmdir($this->dir);
    }

    private function write(string $slug, string $frontmatter, string $body = 'Text'): void
    {
        mkdir("$this->dir/$slug");
        file_put_contents("$this->dir/$slug/post.md", "---\n$frontmatter\n---\n$body");
    }

    private function repo(string $now = '2026-12-21 12:00'): PostRepository
    {
        return new PostRepository($this->dir, new \DateTimeImmutable($now));
    }

    public function testListsNewestFirst(): void
    {
        $this->write('alt', "title: Alt\ndate: 2026-01-01");
        $this->write('neu', "title: Neu\ndate: 2026-12-01");
        $this->write('mitte', "title: Mitte\ndate: 2026-06-01");

        $this->assertSame(['neu', 'mitte', 'alt'], array_map(fn($p) => $p->slug, $this->repo()->all()));
    }

    public function testHidesDraftsAndFuturePosts(): void
    {
        $this->write('ok', "title: Ok\ndate: 2026-01-01");
        $this->write('entwurf', "title: E\ndate: 2026-01-01\ndraft: true");
        $this->write('zukunft', "title: Z\ndate: 2027-01-01");

        $repo = $this->repo();

        $this->assertSame(['ok'], array_map(fn($p) => $p->slug, $repo->all()));
        $this->assertNull($repo->find('entwurf'));
        $this->assertNull($repo->find('zukunft'));
    }

    public function testFindBySlug(): void
    {
        $this->write('hallo', "title: Hallo\ndate: 2026-01-01");

        $this->assertSame('Hallo', $this->repo()->find('hallo')?->title);
        $this->assertNull($this->repo()->find('gibt-es-nicht'));
    }

    public function testFindRejectsPathTraversal(): void
    {
        $this->assertNull($this->repo()->find('../etc/passwd'));
        $this->assertNull($this->repo()->find('Gross'));
    }

    public function testByTag(): void
    {
        $this->write('a', "title: A\ndate: 2026-01-01\ntags: [php]");
        $this->write('b', "title: B\ndate: 2026-01-02\ntags: [js]");

        $this->assertSame(['a'], array_map(fn($p) => $p->slug, $this->repo()->byTag('php')));
    }

    public function testByTagMatchesBySlugSoUmlautTagsAreReachable(): void
    {
        $this->write('a', "title: A\ndate: 2026-01-01\ntags: ['Über PHP']");

        $this->assertSame(['a'], array_map(fn($p) => $p->slug, $this->repo()->byTag('ueber-php')));
    }

    public function testBrokenPostIsSkippedAndReported(): void
    {
        $this->write('gut', "title: Gut\ndate: 2026-01-01");
        $this->write('kaputt', "titel: Falsch\ndate: 2026-01-01");

        $repo = $this->repo();

        $this->assertSame(['gut'], array_map(fn($p) => $p->slug, $repo->all()));
        $this->assertCount(1, $repo->errors());
        $this->assertStringContainsString('kaputt', $repo->errors()[0]);
    }

    public function testMissingDirectoryIsEmpty(): void
    {
        $repo = new PostRepository($this->dir . '/nope', new \DateTimeImmutable());

        $this->assertSame([], $repo->all());
    }

    private function post(string $slug, string $title = 'T', bool $draft = false, string $date = '2026-01-01'): \Blocc\Models\Post
    {
        return new \Blocc\Models\Post($slug, $title, new \DateTimeImmutable($date), null, ['php'], '', $draft, "Text\n");
    }

    public function testSavedPostCanBeReadBackAndIsVisibleInTheSameInstance(): void
    {
        $repo = $this->repo();
        $this->assertSame([], $repo->all());
        $repo->save($this->post('neu', 'Neu'));

        $this->assertSame('Neu', $repo->find('neu')?->title);
        $this->assertSame('Neu', $this->repo()->find('neu')?->title);
        $this->assertFileExists("$this->dir/neu/post.md");
    }

    public function testSaveOverwritesExistingPost(): void
    {
        $repo = $this->repo();
        $repo->save($this->post('a', 'Alt'));
        $repo->save($this->post('a', 'Neu'));

        $this->assertSame('Neu', $this->repo()->find('a')?->title);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badSlugs')]
    public function testSaveRejectsUnsafeSlugs(string $slug): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->repo()->save($this->post($slug));
    }

    /** @return iterable<string, array{string}> */
    public static function badSlugs(): iterable
    {
        yield 'traversal' => ['../x'];
        yield 'uppercase' => ['Gross'];
        yield 'empty' => [''];
        yield 'slash' => ['a/b'];
        yield 'dot' => ['.'];
    }

    public function testEveryIncludesDraftsAndFuturePostsForTheAdmin(): void
    {
        $repo = $this->repo();
        $repo->save($this->post('ok'));
        $repo->save($this->post('entwurf', draft: true));
        $repo->save($this->post('zukunft', date: '2027-01-01'));

        $this->assertCount(3, $repo->every());
        $this->assertCount(1, $repo->all());
        $this->assertTrue($repo->get('entwurf')?->draft);
        $this->assertNotNull($repo->get('zukunft'));
        $this->assertNull($repo->find('entwurf'));
    }

    public function testExists(): void
    {
        $repo = $this->repo();
        $repo->save($this->post('da', draft: true));

        $this->assertTrue($repo->exists('da'));
        $this->assertFalse($repo->exists('weg'));
        $this->assertFalse($repo->exists('../da'));
    }


    public function testByCategoryFindsPublishedPostsBySlugIgnoringCase(): void
    {
        $this->write('a', "title: A\ndate: 2026-01-01\ncategory: Küche & Garten");
        $this->write('b', "title: B\ndate: 2026-01-02\ncategory: Reisen");
        $this->write('c', "title: C\ndate: 2026-01-03\ncategory: Küche & Garten\ndraft: true");

        $this->assertSame(['a'], array_map(fn($p) => $p->slug, $this->repo()->byCategory('kueche-garten')));
        $this->assertSame([], $this->repo()->byCategory('gibt-es-nicht'));
    }

    public function testSearchMatchesTitleSummaryTagsAndBodyCaseInsensitively(): void
    {
        $this->write('t', "title: Rhabarber\ndate: 2026-01-01");
        $this->write('s', "title: S\ndate: 2026-01-02\nsummary: Mit RHABARBER");
        $this->write('g', "title: G\ndate: 2026-01-03\ntags: [rhabarber]");
        $this->write('b', "title: B\ndate: 2026-01-04", 'Ein Text über rhabarber im Beet');
        $this->write('n', "title: N\ndate: 2026-01-05", 'Nichts dazu');

        $this->assertEqualsCanonicalizing(['t', 's', 'g', 'b'], array_map(fn($p) => $p->slug, $this->repo()->search('Rhabarber')));
    }

    public function testSearchFoldsGermanUmlautsInBothDirections(): void
    {
        $this->write('u', "title: Über den Müller\ndate: 2026-01-01");
        $this->write('e', "title: Ueberblick\ndate: 2026-01-02", 'Straße am Fluss');

        $find = fn(string $q): array => array_map(fn($p) => $p->slug, $this->repo()->search($q));
        $this->assertEqualsCanonicalizing(['u', 'e'], $find('über'));
        $this->assertEqualsCanonicalizing(['u', 'e'], $find('ueber'));
        $this->assertSame(['u'], $find('mueller'));
        $this->assertSame(['e'], $find('strasse'));
    }

    public function testSearchToleratesSmallTyposInLongerWordsOnly(): void
    {
        $this->write('d', "title: Datenbank\ndate: 2026-01-01");
        $this->write('b', "title: Blog\ndate: 2026-01-02");
        $this->write('o', "title: ob oder wie\ndate: 2026-01-03");

        $find = fn(string $q): array => array_map(fn($p) => $p->slug, $this->repo()->search($q));
        $this->assertSame(['d'], $find('dattenbank'), 'zusätzlicher Buchstabe');
        $this->assertSame(['d'], $find('datnbank'), 'fehlender Buchstabe');
        $this->assertSame(['b'], $find('blgo'), 'vertauschte Nachbarn');
        $this->assertSame([], $find('ab'), 'kurze Wörter nur exakt');
        $this->assertSame([], $find('datenschutz'), 'zu weit entfernt');
    }

    public function testSearchNeedsAllWordsAndIgnoresDraftsAndBlankQueries(): void
    {
        $this->write('a', "title: Apfel Kuchen\ndate: 2026-01-01");
        $this->write('b', "title: Apfel Saft\ndate: 2026-01-02");
        $this->write('d', "title: Apfel Kuchen Entwurf\ndate: 2026-01-03\ndraft: true");

        $this->assertSame(['a'], array_map(fn($p) => $p->slug, $this->repo()->search('apfel  kuchen')));
        $this->assertSame([], $this->repo()->search('   '));
    }


    public function testRelatedRanksBySharedTagsAndCategoryAndExcludesSelfAndDrafts(): void
    {
        $this->write('self', "title: S\ndate: 2026-01-01\ncategory: Reisen\ntags: [a, b]");
        $this->write('beides', "title: Beides\ndate: 2026-01-02\ncategory: Reisen\ntags: [a]");
        $this->write('tag2', "title: Zwei Tags\ndate: 2026-01-03\ntags: [a, b]");
        $this->write('tag1', "title: Ein Tag\ndate: 2026-01-04\ntags: [b]");
        $this->write('fremd', "title: Fremd\ndate: 2026-01-05\ncategory: Küche\ntags: [x]");
        $this->write('entwurf', "title: Entwurf\ndate: 2026-01-06\ncategory: Reisen\ntags: [a, b]\ndraft: true");
        $repo = $this->repo();

        $slugs = array_map(fn($p) => $p->slug, $repo->related($repo->find('self') ?? throw new \LogicException(), 5));

        $this->assertSame(['beides', 'tag2', 'tag1'], $slugs);
        $this->assertCount(1, $repo->related($repo->find('self'), 1));
    }


    public function testNextScheduledIsTheEarliestFuturePublishedPost(): void
    {
        $this->write('jetzt', "title: A\ndate: 2026-12-01");
        $this->write('spaet', "title: B\ndate: 2027-03-01");
        $this->write('bald', "title: C\ndate: 2027-01-05 08:00");
        $this->write('entwurf', "title: D\ndate: 2026-12-25\ndraft: true");

        $this->assertSame('2027-01-05 08:00', $this->repo()->nextScheduled()?->format('Y-m-d H:i'));
    }

    public function testNextScheduledIsNullWithoutFuturePosts(): void
    {
        $this->write('a', "title: A\ndate: 2026-01-01");

        $this->assertNull($this->repo()->nextScheduled());
    }


    public function testDeleteRemovesTheWholePostFolderAndForgetsThePost(): void
    {
        $this->write('weg', "title: Weg\ndate: 2026-01-01");
        file_put_contents("$this->dir/weg/notiz.txt", 'extra');
        $this->write('bleibt', "title: Bleibt\ndate: 2026-01-02");
        $repo = $this->repo();
        $this->assertNotNull($repo->find('weg'));

        $this->assertTrue($repo->delete('weg'));

        $this->assertDirectoryDoesNotExist("$this->dir/weg");
        $this->assertNull($repo->get('weg'));
        $this->assertNotNull($repo->find('bleibt'));
        $this->assertFalse($repo->delete('weg'), 'zweites Löschen findet nichts mehr');
    }

    public function testDeleteRefusesAnythingThatIsNotAPostSlug(): void
    {
        $this->write('a', "title: A\ndate: 2026-01-01");

        $this->assertFalse($this->repo()->delete('../' . basename($this->dir)));
        $this->assertFalse($this->repo()->delete(''));
        $this->assertDirectoryExists($this->dir);
    }

    public function testFindByAliasOnlyAnswersForPublishedPosts(): void
    {
        $this->write('neu', "title: Neu\ndate: 2026-01-01\naliases: [alt]");
        $this->write('entwurf', "title: E\ndate: 2026-01-02\ndraft: true\naliases: [weg]");

        $this->assertSame('neu', $this->repo()->findByAlias('alt')?->slug);
        $this->assertNull($this->repo()->findByAlias('weg'));
        $this->assertNull($this->repo()->findByAlias('neu'));
    }

    public function testRenamingACategoryChangesEveryPostAndMergesIntoAnExistingOne(): void
    {
        $this->write('a', "title: A\ndate: 2026-01-01\ncategory: Küche");
        $this->write('b', "title: B\ndate: 2026-01-02\ncategory: kueche");
        $this->write('c', "title: C\ndate: 2026-01-03\ncategory: Garten");

        $this->assertSame(2, $this->repo()->renameCategory('Küche', 'Essen'));
        $this->assertSame('Essen', $this->repo()->get('a')?->category);
        $this->assertSame('Essen', $this->repo()->get('b')?->category);
        $this->assertSame('Garten', $this->repo()->get('c')?->category);
        $this->assertSame(0, $this->repo()->renameCategory('gibt-es-nicht', 'X'));
        $this->assertSame(1, $this->repo()->renameCategory('Garten', ''), 'leer entfernt die Kategorie');
        $this->assertSame('', $this->repo()->get('c')?->category);
    }

    public function testRenamingATagKeepsOrderAndDropsDuplicatesWhenMerging(): void
    {
        $this->write('a', "title: A\ndate: 2026-01-01\ntags: [php, Web, blog]");
        $this->write('b', "title: B\ndate: 2026-01-02\ntags: [web, internet]");

        $this->assertSame(2, $this->repo()->renameTag('web', 'Internet'));
        $this->assertSame(['php', 'Internet', 'blog'], $this->repo()->get('a')?->tags);
        $this->assertSame(['Internet'], $this->repo()->get('b')?->tags, 'zusammengeführt ohne Doppelung');
        $this->assertSame(1, $this->repo()->renameTag('php', ''), 'leer entfernt das Schlagwort');
        $this->assertSame(['Internet', 'blog'], $this->repo()->get('a')?->tags);
    }

    public function testTermsCountCategoriesAndTagsBySlugAndKeepTheFirstSpelling(): void
    {
        $post = fn(string $slug, string $category, array $tags): Post => new Post($slug, $slug, new \DateTimeImmutable('2026-01-01'), null, $tags, '', false, '', $category);

        $this->assertSame([
            'categories' => [['name' => 'Küche', 'slug' => 'kueche', 'count' => 2]],
            'tags' => [['name' => 'css', 'slug' => 'css', 'count' => 1], ['name' => 'PHP', 'slug' => 'php', 'count' => 2]],
        ], PostRepository::terms([$post('a', 'Küche', ['PHP', 'css']), $post('b', 'kueche', ['php']), $post('c', '', [])]));
    }

    public function testAFolderWithAnInvalidNameIsReportedAndSkipped(): void
    {
        $this->write('Mein Beitrag', "title: T\ndate: 2026-01-01");

        $this->assertSame([], $this->repo()->all());
        $this->assertStringContainsString('Mein Beitrag', $this->repo()->errors()[0] ?? '');
    }

    public function testADraftHasNoNeighbours(): void
    {
        $this->write('a', "title: A\ndate: 2026-01-01");
        $this->write('entwurf', "title: E\ndate: 2026-02-01\ndraft: true");
        $draft = $this->repo()->get('entwurf') ?? $this->fail('Entwurf fehlt');

        $this->assertSame(['older' => null, 'newer' => null], $this->repo()->neighbours($draft));
    }
}
