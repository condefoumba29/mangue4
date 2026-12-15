<?php
// En-têtes de sécurité et passage obligatoire en HTTPS dès que l'application n'est plus sur le poste local.
if (!function_exists('appliquerSecuriteHttp')) {
    function appliquerSecuriteHttp(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $hote = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $hoteSansPort = preg_replace('/:\d+$/', '', $hote);
        $hoteSansPort = trim($hoteSansPort, '[]');
        // Poste local ou réseau local : localhost, hôte virtuel WAMP sans point (ex. « java1 »),
        // noms en .local / .test / .localhost / .lan, adresses IP privées ou de bouclage.
        $local = $hoteSansPort === ''
            || strpos($hoteSansPort, '.') === false
            || preg_match('/\.(localhost|local|test|lan)$/', $hoteSansPort) === 1
            || (filter_var($hoteSansPort, FILTER_VALIDATE_IP) !== false
                && filter_var($hoteSansPort, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false);

        if (!$https && !$local) {
            // Redirection vers la même adresse en HTTPS (mots de passe et session jamais en clair).
            header('Location: https://' . $hote . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
            exit;
        }
        if ($https) {
            header('Strict-Transport-Security: max-age=31536000');
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: same-origin');
    }
}
appliquerSecuriteHttp();
