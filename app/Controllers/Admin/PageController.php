<?php

declare(strict_types=1);

namespace Blocc\Controllers\Admin;

use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Core\Slug;
use Blocc\Models\Page;

/** Statische Seiten wie Impressum und Über mich. */
final class PageController extends Controller
{
    public function editPage(Request $r, string $slug): Response
    {
        $page = $this->app->pages->get($slug);

        return $page === null
            ? $this->message(404, 'Nicht gefunden', $r)
            : $this->pageForm($r, ['edit' => true, 'slug' => $page->slug, 'title' => $page->title, 'body' => $page->body, 'nav' => $page->nav, 'footer' => $page->footer, 'order' => (string) $page->order, 'draft' => $page->draft]);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $errors
     */
    private function pageForm(Request $r, array $values, array $errors = [], int $status = 200): Response
    {
        return $this->render('page-form', $r, ['v' => $values, 'errors' => $errors, 'pageTitle' => $values['edit'] ? 'Seite bearbeiten' : 'Neue Seite'], $status);
    }

    public function savePage(Request $r): Response
    {
        $in = $r->post;
        $edit = ($in['edit'] ?? '') === '1';
        $title = trim($in['title'] ?? '');
        $given = trim($in['slug'] ?? '');
        $slug = $edit || $given !== '' ? $given : Slug::short($title);
        if ($edit && !$this->app->pages->exists($slug)) {
            return $this->message(404, 'Nicht gefunden', $r);
        }

        $errors = [];
        if ($title === '') {
            $errors[] = 'Bitte einen Titel eingeben.';
        }
        if (!Slug::valid($slug)) {
            $errors[] = 'URL-Slug ungültig – erlaubt sind nur a–z, 0–9 und Bindestrich.';
        } elseif (!$edit && strlen($slug) > Slug::MAX) {
            $errors[] = 'Der URL-Slug ist zu lang (höchstens ' . Slug::MAX . ' Zeichen).';
        } elseif (!$edit && ($this->app->pages->exists($slug) || $this->app->posts->exists($slug))) {
            $errors[] = 'Dieser URL-Slug ist schon vergeben.';
        } elseif (!$edit && $this->app->pages->isReserved($slug)) {
            $errors[] = 'Dieser URL-Slug ist für das Blog reserviert. Bitte einen anderen wählen.';
        }
        $values = [
            'edit' => $edit, 'slug' => $slug, 'title' => $title, 'body' => $in['body'] ?? '',
            'nav' => isset($in['nav']), 'footer' => isset($in['footer']), 'draft' => isset($in['draft']), 'order' => trim($in['order'] ?? '0'),
        ];
        if (preg_match('/^-?\d{1,4}$/', $values['order']) !== 1) {
            $errors[] = 'Die Sortierung muss eine ganze Zahl sein.';
        }
        if ($errors !== []) {
            return $this->pageForm($r, $values, $errors, 422);
        }

        $this->app->pages->save(new Page($slug, $title, (string) preg_replace('/\r\n?/', "\n", $values['body']), $values['nav'], $values['footer'], (int) $values['order'], $values['draft']));
        $this->invalidateCache();

        return $this->redirect("/admin/pages/edit/$slug?saved=1");
    }

    public function deletePage(Request $r, string $slug): Response
    {
        $page = $this->app->pages->get($slug);
        if ($page === null) {
            return $this->message(404, 'Nicht gefunden', $r);
        }
        if ($r->method !== 'POST') {
            return $this->confirmDelete($r, 'Seite', $page->title, "/admin/pages/delete/$slug", "/admin/pages/edit/$slug");
        }
        $this->app->pages->delete($slug);
        $this->invalidateCache();

        return $this->redirect('/admin/pages?deleted=1');
    }

    public function index(Request $r): Response
    {
        return $this->render('pages', $r, ['pages' => $this->app->pages->every(), 'pageTitle' => 'Seiten']);
    }

    public function create(Request $r): Response
    {
        return $this->pageForm($r, ['edit' => false, 'slug' => '', 'title' => '', 'body' => '', 'nav' => false, 'footer' => false, 'order' => '0', 'draft' => false]);
    }
}
