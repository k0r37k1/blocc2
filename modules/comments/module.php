<?php

declare(strict_types=1);

// Kommentare unter Beiträgen mit Moderation. Ein- und ausschalten: Dashboard → „Kommentare“. Die Daten liegen in content/comments.

use Blocc\Modules\Comments\CommentModule;

require_once __DIR__ . '/CommentStore.php';
require_once __DIR__ . '/CommentModule.php';

return new CommentModule(dirname(__DIR__, 2))->register(...);
