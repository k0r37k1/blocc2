<?php

declare(strict_types=1);

namespace Blocc\Controllers\Admin;

use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Models\Settings;

/** Bilder hochladen, anzeigen und löschen. */
final class MediaController extends Controller
{
    /** @param list<string> $errors */
    public function mediaPage(Request $r, array $errors = [], int $status = 200): Response
    {
        return $this->render('media', $r, ['items' => $this->app->media->gallery(), 'errors' => $errors, 'pageTitle' => 'Medien'], $status);
    }

    public function uploadMedia(Request $r): Response
    {
        $file = $r->files['file'] ?? null;
        if ($file === null) {
            return $this->mediaPage($r, ['Bitte eine Bilddatei auswählen.'], 422);
        }
        try {
            $this->app->media->store($file['tmp_name'], $file['name']);
        } catch (\InvalidArgumentException $e) {
            return $this->mediaPage($r, [$e->getMessage()], 422);
        }

        return $this->redirect('/admin/media?saved=1');
    }

    public function deleteImage(Request $r, string $name): Response
    {
        if (!$this->app->media->exists($name)) {
            return $this->message(404, 'Nicht gefunden', $r);
        }
        $users = $this->imageUsers($name);
        if ($r->method !== 'POST' || $users !== []) {
            return $this->confirmDelete($r, 'Bild', $name, "/admin/media/delete/$name", '/admin/media', $users, $r->method === 'POST' ? 422 : 200);
        }
        $this->app->media->delete($name);

        return $this->redirect('/admin/media?deleted=1');
    }

    /** @return list<string> Beiträge und Seiten, die das Bild als Beitragsbild oder im Text verwenden (auch Entwürfe) */
    private function imageUsers(string $name): array
    {
        $users = [];
        foreach ($this->app->posts->every() as $post) {
            if ($post->image === $name || str_contains($post->body, "/uploads/$name-")) {
                $users[] = "Beitrag „{$post->title}“";
            }
        }
        foreach ($this->app->pages->every() as $page) {
            str_contains($page->body, "/uploads/$name-") && $users[] = "Seite „{$page->title}“";
        }
        foreach (['avatar' => 'Profilbild'] + Settings::LOGOS as $key => $label) {
            $this->app->settings->all()[$key] === $name && $users[] = $label;
        }

        return $users;
    }
}
