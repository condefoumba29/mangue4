<?php

function urlCryptoKey(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }

    // Emplacement de la clé (32 octets), par ordre de priorité :
    // 1. variable d'environnement WAMP_URL_ENCRYPTION_KEY_FILE ;
    // 2. fichier url_encryption.key dans le dossier parent du site (hors du dossier public) ;
    // 3. emplacement historique sous WAMP.
    $candidats = [];
    $variable = getenv('WAMP_URL_ENCRYPTION_KEY_FILE');
    if (is_string($variable) && $variable !== '') {
        $candidats[] = $variable;
    }
    $candidats[] = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'url_encryption.key';
    $candidats[] = 'C:\\wamp64\\url_encryption.key';
    $keyPath = '';
    foreach ($candidats as $candidat) {
        if (is_file($candidat) && is_readable($candidat)) {
            $keyPath = $candidat;
            break;
        }
    }
    if ($keyPath === '') {
        throw new RuntimeException('La clé de chiffrement des URL est introuvable ou inaccessible.');
    }

    $key = file_get_contents($keyPath);
    if (!is_string($key) || strlen($key) !== 32) {
        throw new RuntimeException('La clé de chiffrement des URL doit contenir exactement 32 octets.');
    }

    return $key;
}

function chiffrerParametresUrl(array $parametres): string
{
    $contenu = json_encode($parametres, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (strlen($contenu) > 5000) {
        throw new RuntimeException('Les paramètres GET dépassent la taille maximale autorisée.');
    }

    $iv = random_bytes(12);
    $tag = '';
    $chiffre = openssl_encrypt($contenu, 'aes-256-gcm', urlCryptoKey(), OPENSSL_RAW_DATA, $iv, $tag, 'wamp-get-v1', 16);
    if (!is_string($chiffre) || strlen($tag) !== 16) {
        throw new RuntimeException('Le chiffrement des paramètres GET a échoué.');
    }

    $donnees = $iv . $tag . $chiffre;
    return 'v1.' . rtrim(strtr(base64_encode($donnees), '+/', '-_'), '=');
}

function dechiffrerParametresUrl(string $jeton): array
{
    if (!preg_match('/^v1\.([A-Za-z0-9_-]+)$/D', $jeton, $correspondance)) {
        throw new RuntimeException('Le format des paramètres GET chiffrés est invalide.');
    }

    $base64 = strtr($correspondance[1], '-_', '+/');
    $base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);
    $donnees = base64_decode($base64, true);
    if (!is_string($donnees) || strlen($donnees) < 28) {
        throw new RuntimeException('Les paramètres GET chiffrés sont incomplets.');
    }

    $iv = substr($donnees, 0, 12);
    $tag = substr($donnees, 12, 16);
    $chiffre = substr($donnees, 28);
    $contenu = openssl_decrypt($chiffre, 'aes-256-gcm', urlCryptoKey(), OPENSSL_RAW_DATA, $iv, $tag, 'wamp-get-v1');
    if (!is_string($contenu)) {
        throw new RuntimeException('Les paramètres GET chiffrés sont invalides ou ont été modifiés.');
    }

    $parametres = json_decode($contenu, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($parametres)) {
        throw new RuntimeException('Les paramètres GET déchiffrés sont invalides.');
    }

    return $parametres;
}

function normaliserParametresGetChiffres(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        return;
    }

    try {
        if (array_key_exists('__u', $_GET)) {
            if (count($_GET) !== 1 || !is_string($_GET['__u'])) {
                throw new RuntimeException('Les paramètres GET chiffrés sont mal formés.');
            }
            $_GET = dechiffrerParametresUrl($_GET['__u']);
            return;
        }

        if ($_GET === []) {
            return;
        }

        $chemin = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (!is_string($chemin) || $chemin === '' || $chemin[0] !== '/') {
            throw new RuntimeException('Le chemin de la requête GET est invalide.');
        }

        $jeton = chiffrerParametresUrl($_GET);
        header('Cache-Control: no-store');
        header('Location: ' . $chemin . '?__u=' . rawurlencode($jeton), true, 302);
        exit;
    } catch (Throwable $exception) {
        error_log('Chiffrement URL GET : ' . $exception->getMessage());
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'URL invalide : les paramètres ne peuvent pas être déchiffrés.';
        exit;
    }
}
