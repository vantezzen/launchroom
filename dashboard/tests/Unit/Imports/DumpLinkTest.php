<?php

declare(strict_types=1);

use App\Support\Imports\DumpLink;

test('a pasted dump link is https with a host and no credentials, like launchroomd checks it', function (string $link, bool $plainHttp, ?string $error): void {
    expect(DumpLink::error($link, $plainHttp))->toBe($error);
})->with([
    'heroku backup link' => ['https://xfrtu.s3.amazonaws.com/abc/2026-12-06/b001.dump?X-Amz-Signature=deadbeef', false, null],
    'plain http' => ['http://files.example.com/b001.dump', false, 'The link has to start with https://.'],
    'plain http in local development' => ['http://launchroom-dev-src-replay:8080/files/heroku.dump', true, null],
    'another scheme' => ['ftp://files.example.com/b001.dump', true, 'The link has to start with https://.'],
    'credentials' => ['https://user:secret@files.example.com/b001.dump', false, 'The link can’t carry a user name or password. Paste the link the platform printed.'],
    'not a link' => ['b001.dump', false, 'Paste the whole link, starting with https://.'],
    'line break' => ["https://files.example.com/a\nb", false, 'Paste the whole link, starting with https://.'],
]);
