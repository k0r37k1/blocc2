---
title: Code und Tabelle
date: 2026-01-02 08:30
tags: [Technik, PHP]
category: Technik
summary: Beispiel mit Code, Tabelle, Liste und einer sehr langen Zeile.
---
Ein Beispiel mit `readonly`:

## Code

```php
<?php

final readonly class Point
{
    // Kommentar
    public function __construct(public int $x, public string $name = 'Punkt') {}
}
```

```diff
- alt
+ neu
```

## Tabelle

| Version | Unterstützt bis |
|---|---|
| PHP 8.5 | 31.12.2029 |

## Lange Zeile

`aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa`

- [ ] offen
- [x] erledigt
