<?php

/*
 * The web server that outside/watch.sh looks at in the tests (P56), for `php -S`: a page answers as pages.json in the world's
 * folder says, and what is POSTed to it is written down there (Tests\Support\OutsideWorld).
 */

$world = (string) getenv('WATCHED_WORLD');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    file_put_contents($world.'/pushed', ($_SERVER['HTTP_TITLE'] ?? '')."\n".file_get_contents('php://input')."\n", FILE_APPEND);

    return true;
}

$pages = json_decode((string) file_get_contents($world.'/pages.json'), true);
[$status, $text] = $pages[$_SERVER['REQUEST_URI']] ?? [404, 'Not here'];
http_response_code($status);
header('Content-Type: text/plain; charset=utf-8');
echo $text;

return true;
