<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;

final class NoteTest extends WorkspaceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // IDs start over in every test, so the folders must too
        \App\System\Files::remove($this->fileDir());
    }

    public function testPrivateSharedAndAllNotes(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');

        $this->client->loginUser($anna);
        $n = $this->api('POST', '/api/notes', ['title' => 'Angebot', 'body' => 'Preise prüfen']);
        self::assertFalse($n['shared']);

        $this->client->loginUser($ben);
        self::assertSame([], $this->api('GET', '/api/notes'));
        $this->api('GET', '/api/notes/'.$n['id']);
        self::assertSame(404, $this->httpStatus());

        $this->client->loginUser($anna);
        $s = $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['members' => [$ben->getId()]]);
        self::assertSame([$ben->getId()], $s['with']);
        $this->client->loginUser($ben);
        self::assertSame(['Angebot'], array_column($this->api('GET', '/api/notes'), 'title'));
        $r = $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => '<p>Preise geprüft</p>', 'version' => $s['version']]);
        self::assertSame(200, $this->httpStatus());
        $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['all' => true]);
        self::assertSame(403, $this->httpStatus());
        $this->api('DELETE', '/api/notes/'.$n['id']);
        self::assertSame(403, $this->httpStatus());
        $this->api('POST', '/api/notes/'.$n['id'].'/release');
        $this->client->loginUser($clara);
        self::assertSame([], $this->api('GET', '/api/notes'));

        $this->client->loginUser($anna);
        $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['all' => true]);
        $this->client->loginUser($clara);
        $c = $this->api('GET', '/api/notes/'.$n['id']);
        self::assertSame('<p>Preise geprüft</p>', $c['body']);
        self::assertSame($r['version'], $c['version']);
        self::assertSame('Preise geprüft', $this->api('GET', '/api/notes/search?q=geprüft')[0]['preview']);

        $this->client->loginUser($anna);
        $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['all' => false, 'members' => []]);
        $this->client->loginUser($clara);
        self::assertSame([], $this->api('GET', '/api/notes'));
        $this->client->loginUser($anna);
        $this->api('DELETE', '/api/notes/'.$n['id']);
        self::assertSame([], $this->api('GET', '/api/notes'));
    }

    public function testNotesPageLoads(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $this->client->request('GET', '/notes');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#app');
    }

    public function testNobodyOverwritesSomeoneWhoIsWriting(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $n = $this->api('POST', '/api/notes', ['title' => 'Plan']);
        $n = $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['all' => true]);

        $this->client->loginUser($ben);
        $b = $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => 'Ben schreibt', 'version' => $n['version']]);

        $this->client->loginUser($anna);
        self::assertSame('Ben', $this->api('GET', '/api/notes/'.$n['id'])['editing']['name']);
        $r = $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => 'Anna', 'version' => $b['version']]);
        self::assertSame(409, $this->httpStatus());
        self::assertStringContainsString('Ben bearbeitet die Notiz gerade', $r['error']);
        self::assertSame('<p>Ben schreibt</p>', $r['note']['body']);

        $this->client->loginUser($ben);
        $this->api('POST', '/api/notes/'.$n['id'].'/release');
        $this->client->loginUser($anna);
        $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => 'Anna', 'version' => $n['version']]);
        self::assertSame(409, $this->httpStatus());
        $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => 'Ben schreibt, Anna ergänzt', 'version' => $b['version']]);
        self::assertSame(200, $this->httpStatus());
    }

    /** Released by itself after five minutes without input */
    public function testWhoStartsWritingKeepsTheNote(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $n = $this->ok('POST', '/api/notes', ['title' => 'Plan']);
        $id = $n['id'];
        $file = $this->attach($id);
        $n = $this->ok('PUT', "/api/notes/$id/share", ['all' => true]);
        $this->client->loginUser($ben);
        $this->ok('GET', "/api/notes/$id");
        $this->client->loginUser($anna);
        self::assertNull($this->ok('GET', "/api/notes/$id")['editing']);

        $this->client->loginUser($ben);
        $v = $this->ok('PATCH', "/api/notes/$id", ['body' => 'Ben', 'version' => $n['version']])['version'];
        $ago = static fn (int $s) => static::getContainer()->get(\Doctrine\DBAL\Connection::class)->executeStatement('UPDATE notes SET editing_at = ?', [(new \DateTimeImmutable("-$s seconds"))->format('Y-m-d H:i:s')]);
        $ago(280);
        $this->client->loginUser($anna);
        $this->refused(409, 'PATCH', "/api/notes/$id", ['body' => 'Anna', 'version' => $v], 'Ben bearbeitet');
        $this->refused(409, 'DELETE', '/api/notes-files/'.$file['id'], null, 'Ben bearbeitet');
        $this->attach($id, status: 409);
        $this->refused(409, 'DELETE', "/api/notes/$id", null, 'Ben bearbeitet');
        $this->ok('POST', "/api/notes/$id/release");
        self::assertSame('Ben', $this->ok('GET', "/api/notes/$id")['editing']['name']);
        $ago(301);
        self::assertNull($this->ok('GET', "/api/notes/$id")['editing']);
        $this->ok('PATCH', "/api/notes/$id", ['body' => 'Anna', 'version' => $v, 'done' => true]);
        $this->client->loginUser($ben);
        $r = $this->ok('GET', "/api/notes/$id?poll=1");
        self::assertSame([null, false], [$r['editing'], isset($r['links'])]);
    }

    public function testFormattingIsCleanedAndImagesStayPrivate(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $n = $this->api('POST', '/api/notes', ['title' => 'Format']);

        $this->api('POST', '/api/notes/'.$n['id'].'/images', ['image' => 'data:image/png;base64,'.base64_encode('<?php echo 1;')]);
        self::assertSame(422, $this->httpStatus());
        $img = $this->api('POST', '/api/notes/'.$n['id'].'/images', ['image' => 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../fixtures/avatar.jpg'))]);
        self::assertMatchesRegularExpression('#^/api/notes/\d+/images/[a-f0-9]{24}\.jpg$#', $img['src']);

        $html = '<h2 onclick="x()">Titel</h2><p><strong>fett</strong> <em>kursiv</em> <u>unter</u> <s>weg</s> <span data-color="red" data-size="large">rot</span> <span data-color="#ff0000" style="position:fixed">fremd</span> <a href="javascript:alert(1)">böse</a> <a href="https://example.org">gut</a></p>'
            .'<script>alert(1)</script><ul><li><p>eins</p></li></ul><table><tbody><tr><th colspan="2" style="color:red"><p>A</p></th></tr><tr><td><p>B</p></td><td><p>C</p></td></tr></tbody></table>'
            .'<img src="'.$img['src'].'" alt="Foto"><img src="https://tracker.example/pixel.gif"><img src="/api/notes/999/images/aaaaaaaaaaaaaaaaaaaaaaaa.jpg"><iframe src="https://example.org"></iframe>';
        $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => $html, 'version' => $n['version']]);
        $body = $this->api('GET', '/api/notes/'.$n['id'])['body'];
        foreach (['<h2>Titel</h2>', '<strong>fett</strong>', '<em>kursiv</em>', '<u>unter</u>', '<s>weg</s>', '<span data-color="red">rot</span>', '<span>fremd</span>', 'href="https://example.org"', '<li>', '<th colspan="2">', $img['src']] as $keep) {
            self::assertStringContainsString($keep, $body);
        }
        foreach (['onclick', 'javascript:', '<script', 'tracker.example', '/notes/999/', '<iframe', 'style='] as $gone) {
            self::assertStringNotContainsString($gone, $body);
        }
        self::assertStringStartsWith('Titel fett kursiv unter', $this->api('GET', '/api/notes')[0]['preview']);

        $this->client->request('GET', $img['src']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        $this->client->loginUser($ben);
        $this->client->request('GET', $img['src']);
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($anna);
        $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['members' => [$ben->getId()]]);
        $this->client->loginUser($ben);
        $this->client->request('GET', $img['src']);
        self::assertResponseIsSuccessful();
    }

    public function testOldPlainNotesBecomeParagraphs(): void
    {
        self::assertSame('<p>Zeile 1</p><p>a &lt; b</p>', \App\Notes\NoteContent::html("Zeile 1\na < b"));
        self::assertSame('Zeile 1 a < b', \App\Notes\NoteContent::text("Zeile 1\na < b"));
    }

    private function image(int $id): string
    {
        return $this->ok('POST', "/api/notes/$id/images", ['image' => 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../fixtures/avatar.jpg'))])['src'];
    }

    /** @return list<string> */
    private function titles(string $url = '/api/notes'): array { return array_column($this->ok('GET', $url), 'title'); }

    public function testTrashHidesEverywhereAndRestoresAsBefore(): void
    {
        $this->setToday('2027-01-11 10:00');
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $id = $this->ok('POST', '/api/notes', ['title' => 'Protokoll'])['id'];
        $src = $this->image($id);
        $v = $this->ok('PUT', "/api/notes/$id/share", ['members' => [$ben->getId()]])['version'];
        $this->ok('PATCH', "/api/notes/$id", ['body' => '<p>Geheimer Plan</p><img src="'.$src.'">', 'version' => $v]);
        $this->ok('POST', "/api/notes/$id/release");
        $this->ok('POST', '/api/tasks', ['title' => 'Angebot', 'minutes' => 15, 'team' => true, 'newProject' => 'Allgemein', 'fromNote' => $id]);
        $origin = fn (): mixed => $this->ok('GET', '/api/tasks')['team'][0]['origin'];
        $this->client->loginUser($ben);
        $this->ok('PUT', "/api/notes/$id/pin", ['on' => true]);
        self::assertSame(['note' => $id], $origin());

        $this->client->loginUser($anna);
        $before = $this->ok('GET', '/api/changes');
        self::assertTrue($this->ok('DELETE', "/api/notes/$id")['trash']);
        $after = $this->ok('GET', '/api/changes');
        self::assertSame([true, true], [$after['notes'] > $before['notes'], $after['tasks'] > $before['tasks']]);
        foreach ([$anna, $ben] as $m) {
            $this->client->loginUser($m);
            self::assertSame([], $this->titles());
            self::assertSame([], $this->titles('/api/notes/search?q=geheimer'));
            self::assertNull($origin());
            foreach ([['GET', ''], ['GET', '/tasks'], ['PATCH', ''], ['DELETE', ''], ['PUT', '/pin'], ['PUT', '/share'], ['POST', '/release'], ['POST', '/copy'], ['POST', '/images']] as [$method, $u]) {
                $this->api($method, "/api/notes/$id$u", 'GET' === $method ? null : []);
                self::assertSame(404, $this->httpStatus(), "$method $u");
            }
            $this->api('POST', '/api/tasks', ['title' => 'X', 'minutes' => 15, 'fromNote' => $id]);
            self::assertSame(409, $this->httpStatus());
            $this->client->request('GET', $src);
            self::assertResponseStatusCodeSame($m === $anna ? 200 : 404);
        }
        self::assertSame([], $this->ok('GET', '/api/notes/trash'));
        foreach ([['GET', ''], ['POST', '/restore'], ['DELETE', '']] as [$method, $u]) {
            $this->api($method, "/api/notes/trash/$id$u", 'GET' === $method ? null : []);
            self::assertSame(404, $this->httpStatus());
        }
        $this->client->loginUser($anna);
        self::assertSame([['Protokoll', 30]], array_map(static fn (array $n) => [$n['title'], $n['left']], $this->ok('GET', '/api/notes/trash')));
        self::assertStringContainsString('Geheimer Plan', $this->ok('GET', "/api/notes/trash/$id")['body']);
        $this->ok('POST', "/api/notes/trash/$id/restore");
        self::assertSame([], $this->ok('GET', '/api/notes/trash'));
        $this->client->loginUser($ben);
        self::assertSame([true, true], [$this->ok('GET', '/api/notes')[0]['pinned'], $this->ok('GET', "/api/notes/$id")['pinned']]);
        self::assertSame(['note' => $id], $origin());
        $this->api('GET', "/api/notes/trash/$id");
        self::assertSame(404, $this->httpStatus());
    }

    public function testTrashEndsAfterThirtyDaysWithImages(): void
    {
        $this->setToday('2027-01-11 10:00');
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $old = $this->ok('POST', '/api/notes', ['title' => 'Alt'])['id'];
        $src = $this->image($old);
        $now = $this->ok('POST', '/api/notes', ['title' => 'Sofort weg'])['id'];
        $src2 = $this->image($now);
        $this->ok('POST', '/api/tasks', ['title' => 'Aus Alt', 'minutes' => 15, 'team' => true, 'newProject' => 'Allgemein', 'fromNote' => $old]);
        $this->ok('DELETE', "/api/notes/$old");
        $this->ok('DELETE', "/api/notes/$now");
        $this->ok('DELETE', "/api/notes/trash/$now");
        $file = static fn (string $s) => is_file(static::getContainer()->get(\App\Install\InstallState::class)->noteImageDir().'/'.str_replace(['/api/notes/', '/images'], '', $s));
        self::assertSame([true, false], [$file($src), $file($src2)]);
        $purge = static fn (): int => static::getContainer()->get(\App\Notes\Notes::class)->purge();
        $this->setToday('2027-02-09 23:59');
        self::assertSame([1, 0], [$this->ok('GET', '/api/notes/trash')[0]['left'], $purge()]);
        // Gone on day 30, even if the cron job has not run yet
        $this->setToday('2027-02-10 00:01');
        self::assertSame([], $this->ok('GET', '/api/notes/trash'));
        $this->api('POST', "/api/notes/trash/$old/restore");
        self::assertSame(404, $this->httpStatus());
        $this->client->request('GET', $src);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, $purge());
        self::assertFalse($file($src));
        self::assertNull($this->ok('GET', '/api/tasks')['team'][0]['origin'], 'The task stays');
    }

    public function testEmptyNotesLeaveNoTrace(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $id = $this->ok('POST', '/api/notes')['id'];
        self::assertFalse($this->ok('DELETE', "/api/notes/$id")['trash']);
        self::assertSame([], $this->ok('GET', '/api/notes/trash'));
    }

    public function testEveryonePinsForThemselves(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $id = $this->ok('POST', '/api/notes', ['title' => 'Zugänge'])['id'];
        $this->ok('PUT', "/api/notes/$id/share", ['all' => true]);
        $this->client->loginUser($ben);
        $was = $this->ok('GET', "/api/notes/$id");
        $this->ok('PUT', "/api/notes/$id/pin", ['on' => true]);
        $this->ok('PUT', "/api/notes/$id/pin", ['on' => true]);
        self::assertSame(['pinned' => true] + $was, ['pinned' => $this->ok('GET', "/api/notes/$id")['pinned']] + $was);
        self::assertSame([$was['version'], $was['updatedAt']], [$this->ok('GET', "/api/notes/$id")['version'], $this->ok('GET', "/api/notes/$id")['updatedAt']]);
        $this->client->loginUser($anna);
        self::assertFalse($this->ok('GET', '/api/notes')[0]['pinned']);
        $this->client->loginUser($ben);
        $this->ok('PUT', "/api/notes/$id/pin", ['on' => false]);
        self::assertFalse($this->ok('GET', '/api/notes')[0]['pinned']);
    }

    public function testEveryAddressNeedsAccess(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');
        $this->client->loginUser($ben);
        $id = $this->ok('POST', '/api/notes', ['title' => 'Vertraulich'])['id'];
        $src = $this->image($id);
        $this->ok('PUT', "/api/notes/$id/share", ['members' => [$clara->getId()]]);
        $this->ok('POST', '/api/tasks', ['title' => 'Aufgabe', 'minutes' => 15, 'team' => true, 'newProject' => 'Allgemein', 'fromNote' => $id]);
        $none = function (string $who, int $status) use ($id, $src): void {
            foreach ([['GET', ''], ['GET', '/tasks'], ['PATCH', ''], ['DELETE', ''], ['PUT', '/pin'], ['PUT', '/share'], ['POST', '/release'], ['POST', '/copy'], ['POST', '/images']] as [$method, $u]) {
                $this->api($method, "/api/notes/$id$u", 'GET' === $method ? null : ['on' => true, 'all' => true]);
                self::assertSame($status, $this->httpStatus(), "$who: $method $u");
            }
            $this->client->request('GET', $src);
            self::assertResponseStatusCodeSame($status, $who);
            if (404 === $status) {
                self::assertStringNotContainsString('Vertraulich', (string) json_encode([$this->ok('GET', '/api/notes'), $this->ok('GET', '/api/notes/search?q=vertraulich'), $this->ok('GET', '/api/notes/trash')]));
                self::assertNull($this->ok('GET', '/api/tasks')['team'][0]['origin'], $who);
            }
        };
        $this->client->loginUser($anna);
        $none('Admin ohne Zugriff', 404);
        $this->client->loginUser($clara);
        self::assertSame(['Vertraulich'], $this->titles());
        $this->client->request('GET', $src);
        self::assertResponseIsSuccessful();
        // The browser revalidates images every time, so the end of sharing applies at once
        self::assertStringContainsString('no-cache', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $this->client->request('GET', $src, server: ['HTTP_IF_NONE_MATCH' => (string) $this->client->getResponse()->headers->get('ETag')]);
        self::assertResponseStatusCodeSame(304);
        $this->ok('PUT', "/api/notes/$id/pin", ['on' => true]);
        $this->client->loginUser($ben);
        $this->ok('PUT', "/api/notes/$id/share", ['members' => []]);
        $this->client->loginUser($clara);
        $none('nach dem Ende des Teilens', 404);
        $this->client->getCookieJar()->clear();
        $none('abgemeldet', 302);
        foreach ([['GET', '/api/notes'], ['POST', '/api/notes'], ['GET', '/api/notes/search?q=ab'], ['GET', '/api/notes/trash'], ['GET', "/api/notes/trash/$id"], ['POST', "/api/notes/trash/$id/restore"], ['DELETE', "/api/notes/trash/$id"]] as [$method, $u]) {
            $this->api($method, $u, 'GET' === $method ? null : []);
            self::assertSame(302, $this->httpStatus(), $u);
        }
        $this->client->loginUser($ben);
        self::assertSame(['Vertraulich'], $this->titles());
    }

    /** One's own text when someone else was faster: a private note with its own images */
    public function testCopyKeepsImages(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $id = $this->ok('POST', '/api/notes', ['title' => 'Plan'])['id'];
        $src = $this->image($id);
        $this->ok('PUT', "/api/notes/$id/share", ['members' => [$ben->getId()]]);
        $body = '<p onclick="x()">Mein Text</p><img src="'.$src.'"><img src="/api/notes/999/images/aaaaaaaaaaaaaaaaaaaaaaaa.jpg">';
        $this->client->loginUser($ben);
        $copy = $this->ok('GET', '/api/notes/'.$this->ok('POST', "/api/notes/$id/copy", ['title' => 'Plan (meine Fassung)', 'body' => $body])['id']);
        self::assertSame([true, false, null], [$copy['mine'], $copy['shared'], $copy['editing']]);
        self::assertStringNotContainsString('onclick', $copy['body']);
        self::assertStringNotContainsString("/notes/$id/", $copy['body']);
        self::assertSame(1, substr_count($copy['body'], '<img'));
        self::assertSame(1, preg_match('#src="([^"]+)"#', $copy['body'], $m));
        $this->client->loginUser($anna);
        $this->client->request('GET', $m[1]);
        self::assertResponseStatusCodeSame(404);
        $this->ok('PUT', "/api/notes/$id/share", ['members' => []]);
        $this->ok('DELETE', "/api/notes/$id");
        $this->client->loginUser($ben);
        $this->client->request('GET', $m[1]);
        self::assertResponseIsSuccessful();
        $this->api('POST', "/api/notes/$id/copy", ['title' => 'x', 'body' => $body]);
        self::assertSame(404, $this->httpStatus());
    }

    public function testShrinkingRemovesImagesAndIgnoresTheTrash(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($ben);
        $src = [];
        foreach (['Offen', 'Gelöscht'] as $t) {
            $id = $this->ok('POST', '/api/notes', ['title' => $t])['id'];
            $src[] = $this->image($id);
            $this->ok('PUT', "/api/notes/$id/share", ['all' => true]);
        }
        $this->ok('DELETE', "/api/notes/$id");
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($anna);
        self::assertSame(['notes' => 1, 'contacts' => 0], $this->ok('GET', '/api/admin/workspace')['shrinkMembers'][(string) $ben->getId()]);
        $this->ok('DELETE', '/api/admin/members/'.$ben->getId().'?shared=delete');
        foreach ($src as $s) {
            self::assertFileDoesNotExist(static::getContainer()->get(\App\Install\InstallState::class)->noteImageDir().'/'.str_replace(['/api/notes/', '/images'], '', $s));
        }
        self::assertSame([], $this->ok('GET', '/api/notes'));
    }

    public function testTooLongIsRefusedNotCut(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $n = $this->ok('POST', '/api/notes', ['title' => 'Lang']);
        $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => str_repeat('a', \App\Entity\Note::MAX_BODY + 1), 'version' => $n['version']]);
        self::assertSame(422, $this->httpStatus());
        self::assertSame('', $this->ok('GET', '/api/notes/'.$n['id'])['body']);
    }

    public function testImagesAreLimited(): void
    {
        $anna = $this->member('anna');
        $this->client->loginUser($anna);
        $id = $this->api('POST', '/api/notes', ['title' => 'Bilder'])['id'];
        $img = ['image' => 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../fixtures/avatar.jpg'))];
        $this->ok('POST', "/api/notes/$id/images", $img);
        $dir = static::getContainer()->get(\App\Install\InstallState::class)->noteImageDir();
        for ($i = 1; $i < 100; ++$i) {
            touch("$dir/$id/$i.jpg");
        }
        $this->refused(413, 'POST', "/api/notes/$id/images", $img, 'höchstens 100 Bilder');
        // The file is sparse and takes no real space
        $other = $this->api('POST', '/api/notes', ['title' => 'Mehr'])['id'];
        $f = fopen("$dir/$id/1.jpg", 'r+');
        self::assertIsResource($f);
        ftruncate($f, 500 << 20);
        fclose($f);
        clearstatcache();
        $this->refused(413, 'POST', "/api/notes/$other/images", $img, '500 MB');
        array_map(unlink(...), glob("$dir/$id/*") ?: []);
        clearstatcache();
        $this->ok('POST', "/api/notes/$other/images", $img);
    }

    /** @return array<string, mixed> */
    private function attach(int $id, string $name = 'Angebot.pdf', string $mime = 'application/pdf', string $data = '%PDF-1.4 Inhalt', int $status = 200): array
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'ws');
        file_put_contents($tmp, $data);
        $this->client->request('POST', "/api/notes/$id/files", files: ['file' => new \Symfony\Component\HttpFoundation\File\UploadedFile($tmp, $name, $mime, null, true)], server: ['HTTP_X_WORKSPACE' => '1']);
        self::assertSame($status, $this->httpStatus(), (string) $this->client->getResponse()->getContent());
        @unlink($tmp);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function fileDir(): string { return static::getContainer()->get(\App\Install\InstallState::class)->noteFileDir(); }

    /** @return list<string> what is really stored on the web space */
    private function stored(int $id): array { return glob($this->fileDir()."/$id/*") ?: []; }

    private function fileStatus(int $file, string $more = ''): int
    {
        $this->client->request('GET', "/api/notes/files/$file$more");

        return $this->httpStatus();
    }

    public function testFilesBelongToWhoSeesTheNote(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $id = $this->ok('POST', '/api/notes', ['title' => 'Mit Datei'])['id'];
        $f = $this->attach($id, 'Angebot für Müller.pdf');
        self::assertSame(['name' => 'Angebot für Müller.pdf', 'mime' => 'application/pdf', 'size' => 15], array_diff_key($f, ['id' => 1]));
        self::assertSame([$f], $this->ok('GET', "/api/notes/$id")['files']);
        self::assertSame(200, $this->fileStatus($f['id'], '?view=1'));
        $h = $this->client->getResponse()->headers;
        self::assertStringStartsWith('inline', (string) $h->get('Content-Disposition'));
        self::assertSame('nosniff', $h->get('X-Content-Type-Options'));
        self::assertSame('%PDF-1.4 Inhalt', $this->client->getInternalResponse()->getContent());
        $x = $this->attach($id, 'seite.html', 'text/html', '<script>1</script>');
        $this->fileStatus($x['id'], '?view=1');
        self::assertStringStartsWith('attachment', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertStringContainsString('sandbox', (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));

        $this->client->loginUser($ben);
        self::assertSame(404, $this->fileStatus($f['id']));
        $this->attach($id, status: 404);
        $this->refused(404, 'GET', "/api/notes/$id/files");
        $this->refused(404, 'DELETE', '/api/notes-files/'.$f['id']);
        $this->client->loginUser($anna);
        $this->ok('PUT', "/api/notes/$id/share", ['all' => true]);
        $this->client->loginUser($ben);
        self::assertSame(200, $this->fileStatus($f['id']));
        $this->ok('DELETE', '/api/notes-files/'.$x['id']);
        $b = $this->attach($id, 'Von Ben.txt', 'text/plain', 'hallo');
        self::assertSame([$f, $b], $this->ok('GET', "/api/notes/$id/files"));
        self::assertCount(2, $this->stored($id));

        $this->client->loginUser($anna);
        $this->ok('DELETE', "/api/notes/$id");
        self::assertSame(200, $this->fileStatus($f['id']));
        self::assertSame([$f, $b], $this->ok('GET', "/api/notes/trash/$id")['files']);
        $this->refused(404, 'DELETE', '/api/notes-files/'.$f['id']);
        $this->client->loginUser($ben);
        self::assertSame(404, $this->fileStatus($f['id']));
    }

    public function testFilesLeaveWithTheNote(): void
    {
        $this->setToday('2027-01-11 10:00');
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        [$one, $hand, $late] = array_map(fn (string $t): int => $this->ok('POST', '/api/notes', ['title' => $t])['id'], ['Einzeln', 'Von Hand', 'Abgelaufen']);
        $files = array_map(fn (int $id): array => $this->attach($id), [$one, $hand, $late]);
        $this->ok('DELETE', '/api/notes-files/'.$files[0]['id']);
        self::assertDirectoryDoesNotExist($this->fileDir()."/$one");
        $this->ok('DELETE', "/api/notes/$hand");
        $this->ok('DELETE', "/api/notes/$late");
        self::assertCount(1, $this->stored($hand), 'It stays in the bin');
        $this->ok('DELETE', "/api/notes/trash/$hand");
        self::assertDirectoryDoesNotExist($this->fileDir()."/$hand");
        $this->setToday('2027-02-10 00:01');
        self::assertSame(404, $this->fileStatus($files[2]['id']));
        self::assertSame(1, static::getContainer()->get(\App\Notes\Notes::class)->purge());
        self::assertDirectoryDoesNotExist($this->fileDir()."/$late");
        self::assertSame(0, $this->em()->getRepository(\App\Entity\NoteFile::class)->count([]));

        $id = $this->ok('POST', '/api/notes', ['title' => ''])['id'];
        $this->attach($id);
        self::assertTrue($this->ok('DELETE', "/api/notes/$id")['trash']);
    }

    public function testFilesWhenSomeoneLeaves(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->member('clara');
        $this->client->loginUser($ben);
        $private = $this->ok('POST', '/api/notes', ['title' => 'Privat'])['id'];
        $shared = $this->ok('POST', '/api/notes', ['title' => 'Geteilt'])['id'];
        $this->attach($private);
        $f = $this->attach($shared);
        $this->ok('PUT', "/api/notes/$shared/share", ['all' => true]);
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($anna);
        $this->ok('DELETE', '/api/admin/members/'.$ben->getId());
        self::assertDirectoryDoesNotExist($this->fileDir()."/$private");
        if ([] !== $this->ok('GET', '/api/notes')) {
            self::assertSame(200, $this->fileStatus($f['id']));
        } else {
            self::assertDirectoryDoesNotExist($this->fileDir()."/$shared");
        }
    }

    public function testNightlySweepRemovesWhatBelongsToNothing(): void
    {
        $this->client->loginUser($this->member('anna'));
        $id = $this->ok('POST', '/api/notes', ['title' => 'Da'])['id'];
        $this->attach($id);
        $img = static::getContainer()->get(\App\Install\InstallState::class)->noteImageDir();
        $make = function (string $p, int $at): string {
            is_dir(\dirname($p)) || mkdir(\dirname($p), 0777, true);
            touch($p, $at);

            return $p;
        };
        $old = time() - 90000;
        $lost = [$make("$img/999991/".str_repeat('a', 24).'.jpg', $old), $make($this->fileDir().'/999992/'.str_repeat('b', 24), $old)];
        array_map(static fn (string $p) => touch(\dirname($p), $old), $lost);
        $lost[] = $make($this->fileDir()."/$id/".str_repeat('c', 24), $old);
        $fresh = $make($this->fileDir()."/$id/".str_repeat('d', 24), time());
        $mine = $this->em()->getRepository(\App\Entity\NoteFile::class)->findOneBy([])?->getKey();
        touch($this->fileDir()."/$id/$mine", $old);
        static::getContainer()->get(\App\Notes\NoteFiles::class)->sweep();
        foreach ($lost as $p) {
            self::assertFileDoesNotExist($p);
        }
        self::assertFileExists($fresh);
        self::assertFileExists($this->fileDir()."/$id/$mine");
        unlink($fresh);
    }

    public function testFilesAreLimited(): void
    {
        $anna = $this->member('anna');
        $this->client->loginUser($anna);
        $id = $this->ok('POST', '/api/notes', ['title' => 'Viel'])['id'];
        $first = $this->attach($id);
        $em = $this->em();
        $n = $em->find(\App\Entity\Note::class, $id);
        self::assertNotNull($n);
        for ($i = 1; $i < 50; ++$i) {
            $em->persist(new \App\Entity\NoteFile($n, str_pad((string) $i, 24, '0'), 'x', 'text/plain', 1));
        }
        $em->flush();
        self::assertStringContainsString('höchstens 50 Dateien', $this->attach($id, status: 413)['error']);
        $other = $this->ok('POST', '/api/notes', ['title' => 'Mehr'])['id'];
        $f = fopen($this->stored($id)[0], 'r+');
        self::assertIsResource($f);
        ftruncate($f, 500 << 20);
        fclose($f);
        clearstatcache();
        self::assertStringContainsString('500 MB', $this->attach($other, status: 413)['error']);
        $this->refused(413, 'POST', "/api/notes/$other/images", ['image' => 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../fixtures/avatar.jpg'))], '500 MB');
        $this->ok('DELETE', '/api/notes-files/'.$first['id']);
        clearstatcache();
        $this->attach($other);
    }

    public function testLinksBetweenNotes(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $goal = $this->ok('POST', '/api/notes', ['title' => 'Ziel']);
        $from = $this->ok('POST', '/api/notes', ['title' => 'Geheim']);
        $id = $goal['id'];
        $html = "<p><a href=\"/notes/$id\">Ziel</a> <a href=\"/notes/$id/x\">a</a> <a href=\"/logout\">b</a> <a href=\"//fremd.example/notes/$id\">c</a> <a href=\"javascript:alert(1)\">d</a> <a href=\"https://example.org/\">e</a></p>";
        $this->ok('PATCH', '/api/notes/'.$from['id'], ['body' => $html, 'version' => $from['version']]);
        $body = $this->ok('GET', '/api/notes/'.$from['id'])['body'];
        preg_match_all('#href="([^"]*)"#', $body, $m);
        self::assertSame(["/notes/$id", 'https://example.org/'], $m[1]);
        self::assertSame([['id' => $from['id'], 'title' => 'Geheim']], $this->ok('GET', "/api/notes/$id")['links']);
        self::assertSame([], $this->ok('GET', '/api/notes/'.$from['id'])['links']);

        $this->ok('PUT', "/api/notes/$id/share", ['all' => true]);
        $this->client->loginUser($ben);
        self::assertSame([], $this->ok('GET', "/api/notes/$id")['links'], 'Anna\'s private note stays hidden');
        $this->client->loginUser($anna);
        $this->ok('DELETE', '/api/notes/'.$from['id']);
        self::assertSame([], $this->ok('GET', "/api/notes/$id")['links']);

        $this->client->request('GET', "/notes/$id");
        self::assertResponseIsSuccessful();
    }

    public function testCodeStaysExactlyAsWritten(): void
    {
        $this->client->loginUser($this->member('anna'));
        $n = $this->ok('POST', '/api/notes', ['title' => 'Skript']);
        $code = "if [[ \$a < 3 && \"\$b\" ]]; then\n\n\techo '<script>alert(1)</script>'  # <img src=x onerror=y>\n    ls /notes/1 | grep \"a href=\\\"/notes/5\\\"\"\nfi";
        $this->ok('PATCH', '/api/notes/'.$n['id'], ['version' => $n['version'], 'body' => '<pre class="x" onclick="y()"><code class="language-bash">'.htmlspecialchars($code).'</code></pre><p>Ende</p>']);
        $body = $this->ok('GET', '/api/notes/'.$n['id'])['body'];
        self::assertMatchesRegularExpression('#^<pre><code>[^<]*</code></pre><p>Ende</p>$#', $body);
        $d = new \DOMDocument();
        $d->loadHTML('<?xml encoding="utf-8"?>'.$body);
        self::assertSame($code, $d->getElementsByTagName('code')->item(0)?->textContent);
        $v = $this->ok('GET', '/api/notes/'.$n['id'])['version'];
        $this->ok('PATCH', '/api/notes/'.$n['id'], ['version' => $v, 'body' => $body]);
        self::assertSame($body, $this->ok('GET', '/api/notes/'.$n['id'])['body']);
        self::assertCount(1, $this->ok('GET', '/api/notes/search?q=echo'));
        self::assertStringEndsWith('fi Ende', $this->ok('GET', '/api/notes')[0]['preview']);
    }
}
