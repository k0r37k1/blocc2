<?php declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Models\Update;

/** Fester Schlüssel nur für Tests; der echte liegt außerhalb des Projekts. */
final class TestKey
{
    public static function public(): string
    {
        return base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(str_repeat('t', 32))));
    }

    /**
     * Inhalt von signature.txt: erste Zeile Signatur, danach die Liste des kompletten Zielstands.
     *
     * @param array<string, string> $files
     */
    public static function sign(array $files): string
    {
        $hashes = array_map(fn (string $content): string => hash('sha256', $content), $files);

        $manifest = Update::manifest($hashes);

        return base64_encode(sodium_crypto_sign_detached($manifest, sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat('t', 32))))) . "\n" . $manifest;
    }
}
