<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Contact;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\SharedAccess;
use App\Mail\DemoGateway;

final class ContactTest extends WorkspaceTestCase
{
    private Member $anna;
    private Member $ben;
    private Member $clara;
    private int $info;

    protected function setUp(): void
    {
        parent::setUp();
        $this->anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->ben = $this->member('ben');
        $this->clara = $this->member('clara');
        $this->info = $this->box(null, 'info@firma.example', [$this->ben, $this->clara]);
        $this->client->loginUser($this->ben);
    }

    /** @param list<Member> $team */
    private function box(?Member $owner, string $addr, array $team = []): int
    {
        $owner = null === $owner ? null : $this->em()->find(Member::class, $owner->getId());
        $a = new MailAccount($owner, null === $owner ? MailAccount::SHARED : MailAccount::PROTECTED, 'Büro', $addr, 'Firma');
        $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', $addr);
        $a->setPassword('demo');
        $this->em()->persist($a);
        foreach ($team as $m) {
            $this->em()->persist(new SharedAccess($a, $m));
        }
        $this->em()->flush();
        static::getContainer()->get(DemoGateway::class)->reset($a);

        return (int) $a->getId();
    }

    /** @return list<string> */
    private function names(string $q = ''): array { return array_column($this->ok('GET', '/api/contacts'.$q), 'name'); }

    public function testEachBookKeepsItsOwn(): void
    {
        $lisa = $this->ok('POST', '/api/contacts', ['name' => 'Lisa privat', 'address' => 'Lisa@Cafe.example']);
        self::assertSame(['lisa@cafe.example', null], [$lisa['address'], $lisa['box']]);
        $shared = $this->ok('POST', '/api/contacts', ['name' => 'Lisa', 'address' => 'lisa@cafe.example', 'account' => $this->info, 'position' => 'Inhaberin', 'company' => 'Café', 'street' => 'Ring 1', 'zip' => '50667', 'city' => 'Köln']);
        self::assertSame([$this->info, 'Inhaberin', 'Ring 1', '50667', 'Köln'], [$shared['box'], $shared['position'], $shared['street'], $shared['zip'], $shared['city']]);
        $this->refused(409, 'POST', '/api/contacts', ['name' => 'Noch eine', 'address' => 'lisa@cafe.example'], 'steht schon');
        self::assertSame([['Lisa privat'], ['Lisa']], [$this->names(), $this->names('?account='.$this->info)]);
        self::assertSame(['Lisa', 'Lisa privat'], $this->names('/all'));
        $mine = $this->box($this->ben, 'ben@firma.example');
        self::assertSame(['Lisa privat'], $this->names('?account='.$mine));

        $this->client->loginUser($this->clara);
        self::assertSame([[], ['Lisa'], ['Lisa']], [$this->names(), $this->names('?account='.$this->info), $this->names('/all')]);
        self::assertSame('0221 1', $this->ok('PATCH', '/api/contacts/'.$shared['id'], ['phone' => '0221 1'])['phone']);
        $this->nothing($lisa['id']);
        $this->refused(404, 'GET', '/api/contacts?account='.$mine);
    }

    public function testAdminWithoutAccessSeesNothing(): void
    {
        $own = $this->ok('POST', '/api/contacts', ['name' => 'Privat', 'address' => 'p@x.example'])['id'];
        $box = $this->ok('POST', '/api/contacts', ['name' => 'Im Postfach', 'address' => 'b@x.example', 'account' => $this->info])['id'];
        $this->client->loginUser($this->anna);
        self::assertSame([], $this->names('/all'));
        foreach (['?account=', '/find?address=b@x.example&account=', '/suggest?q=im&account='] as $u) {
            $this->refused(404, 'GET', '/api/contacts'.$u.$this->info);
        }
        $this->refused(404, 'POST', '/api/contacts', ['name' => 'X', 'address' => 'x@x.example', 'account' => $this->info]);
        $this->nothing($own);
        $this->nothing($box);
    }

    public function testAccessEndsAtOnce(): void
    {
        $id = $this->ok('POST', '/api/contacts', ['name' => 'Kunde', 'address' => 'k@x.example', 'account' => $this->info])['id'];
        $this->client->loginUser($this->clara);
        self::assertSame(['Kunde'], $this->names('?account='.$this->info));
        $this->client->loginUser($this->anna);
        $this->ok('PATCH', '/api/admin/shared/'.$this->info, ['members' => [$this->ben->getId()]]);
        $this->client->loginUser($this->clara);
        $this->refused(404, 'GET', '/api/contacts?account='.$this->info);
        self::assertSame([], $this->names('/all'));
        $this->nothing($id);
        $this->client->loginUser($this->ben);
        self::assertSame(['Kunde'], $this->names('?account='.$this->info));
    }

    private function nothing(int $id): void
    {
        foreach ([['PATCH', ''], ['DELETE', ''], ['POST', '/restore']] as [$m, $u]) {
            $this->refused(404, $m, "/api/contacts/$id$u", ['name' => 'Übernommen']);
        }
        self::assertNotSame('Übernommen', $this->em()->find(Contact::class, $id)?->getName());
    }

    public function testStrangersGetNothing(): void
    {
        $id = $this->ok('POST', '/api/contacts', ['name' => 'Geheim', 'address' => 'g@x.example'])['id'];
        $this->client->getCookieJar()->clear();
        foreach ([['GET', ''], ['GET', '/all'], ['GET', '/find?address=g@x.example'], ['GET', '/history?address=g@x.example'], ['GET', '/suggest?q=g'], ['POST', ''], ['PATCH', "/$id"], ['DELETE', "/$id"], ['POST', "/$id/restore"]] as [$m, $u]) {
            $r = $this->api($m, '/api/contacts'.$u, 'GET' === $m ? null : []);
            self::assertNotSame(200, $this->httpStatus(), "$m $u");
            self::assertStringNotContainsString('Geheim', (string) json_encode($r));
        }
    }

    public function testNeedsNameAddressAndPossibleBirthday(): void
    {
        $this->refused(422, 'POST', '/api/contacts', ['address' => 'a@x.example'], 'Namen');
        $this->refused(422, 'POST', '/api/contacts', ['name' => 'A', 'address' => 'kein'], 'gültige');
        $this->refused(422, 'POST', '/api/contacts', ['name' => 'A', 'address' => ['a@x.example']], 'gültige');
        foreach (['02-30', '1990-02-29', '3000-01-01', '14.03.'] as $bad) {
            $this->refused(422, 'POST', '/api/contacts', ['name' => 'A', 'address' => 'a@x.example', 'birthday' => $bad], 'Tag gibt es nicht');
        }
        $c = $this->ok('POST', '/api/contacts', ['name' => 'A', 'address' => 'a@x.example', 'birthday' => '02-29']);
        $this->ok('POST', '/api/contacts', ['name' => 'B', 'address' => 'b@x.example']);
        $this->refused(409, 'PATCH', '/api/contacts/'.$c['id'], ['address' => 'B@x.example']);
        self::assertSame('neu@x.example', $this->ok('PATCH', '/api/contacts/'.$c['id'], ['address' => 'neu@x.example'])['address']);
        $this->refused(422, 'PATCH', '/api/contacts/'.$c['id'], ['name' => ' ']);
    }

    public function testDeleteAndRestore(): void
    {
        $c = $this->ok('POST', '/api/contacts', ['name' => 'Lisa', 'address' => 'lisa@cafe.example', 'phone' => '1']);
        $this->ok('DELETE', '/api/contacts/'.$c['id']);
        self::assertSame([], $this->names());
        $this->ok('POST', '/api/contacts/'.$c['id'].'/restore');
        self::assertSame(['Lisa'], $this->names());
        $this->ok('DELETE', '/api/contacts/'.$c['id']);
        self::assertSame('', $this->ok('POST', '/api/contacts', ['name' => 'Neu', 'address' => 'lisa@cafe.example'])['phone']);
    }

    public function testWritingFillsTheBookOfTheMailbox(): void
    {
        $mine = $this->box($this->ben, 'ben@firma.example');
        $this->ok('POST', "/api/mail/$mine/send", ['to' => ['Lena Berg <lena@berg.example>', 'noreply@x.example', 'info@firma.example'], 'subject' => 'Hallo', 'html' => 'Text']);
        $this->ok('POST', '/api/mail/'.$this->info.'/send', ['to' => ['kunde@x.example'], 'cc' => ['chef@x.example'], 'subject' => 'Hallo', 'html' => 'Text']);
        self::assertSame([['Lena Berg'], ['chef@x.example', 'kunde@x.example']], [$this->names(), $this->names('?account='.$this->info)]);
        $s = fn (int $acct, string $q) => array_column($this->ok('GET', "/api/contacts/suggest?q=$q&account=$acct"), 'addr');
        self::assertSame([['lena@berg.example'], []], [$s($mine, 'berg'), $s($this->info, 'berg')]);
        self::assertSame([[], ['kunde@x.example']], [$s($mine, 'kunde'), $s($this->info, 'kunde')]);
        $this->ok('DELETE', '/api/contacts/'.$this->ok('GET', '/api/contacts')[0]['id']);
        $this->ok('POST', "/api/mail/$mine/send", ['to' => ['lena@berg.example'], 'subject' => 'Hallo', 'html' => 'Text']);
        self::assertSame([], $this->names());
    }

    public function testBirthdaysComeOnlyFromOwnContacts(): void
    {
        $this->ok('POST', '/api/contacts', ['name' => 'Schaltjahr', 'address' => 'leap@example.de', 'birthday' => '2000-02-29']);
        $this->ok('POST', '/api/contacts', ['name' => 'Kunde', 'address' => 'kunde@example.de', 'birthday' => '03-10', 'account' => $this->info]);
        $r = $this->ok('GET', '/api/calendar?from=2027-02-01&to=2027-03-31');
        self::assertSame(['2027-02-28'], array_keys($r['birthdays']));
        self::assertSame(['name', 'id'], array_keys($r['birthdays']['2027-02-28'][0]));
        $this->client->loginUser($this->clara);
        self::assertSame([], $this->ok('GET', '/api/calendar?from=2027-02-01&to=2027-03-31')['birthdays']);
    }

    public function testHistoryShowsOnlyMailboxesAndEventsWithAccess(): void
    {
        $demo = static::getContainer()->get(DemoGateway::class);
        $put = function (int $box, string $subject, string $folder = 'INBOX') use ($demo): void {
            $demo->put($this->em()->find(MailAccount::class, $box) ?? throw new \LogicException(), $folder, ['from' => 'Lisa', 'fromAddr' => 'lisa@cafe.example', 'to' => [], 'cc' => [], 'subject' => $subject, 'date' => date(DATE_ATOM), 'seen' => false, 'messageId' => bin2hex(random_bytes(4)).'@x', 'inReplyTo' => '', 'references' => [], 'html' => 'Hallo', 'text' => 'Hallo', 'attachments' => []]);
        };
        $put($this->box($this->ben, 'ben@firma.example'), 'Bei Ben');
        $put($this->box($this->clara, 'clara@firma.example'), 'Bei Clara');
        $put($this->info, 'Im Postfach');
        $put($this->info, 'Müll', 'Junk');
        $day = (new \DateTimeImmutable('+3 days'))->format('Y-m-d');
        $this->ok('POST', '/api/events', ['title' => 'Bens Treffen', 'day' => $day, 'start' => 600, 'minutes' => 60, 'guests' => [['email' => 'lisa@cafe.example', 'name' => 'Lisa']]]);
        $h = $this->ok('GET', '/api/contacts/history?address=Lisa@cafe.example');
        $subjects = array_values(array_diff(array_column($h['mails'], 'subject'), ['Einladung: Bens Treffen']));
        sort($subjects);
        self::assertSame([['Bei Ben', 'Im Postfach'], ['Bens Treffen']], [$subjects, array_column($h['events'], 'title')]);
        $this->client->loginUser($this->clara);
        $h = $this->ok('GET', '/api/contacts/history?address=lisa@cafe.example');
        self::assertEqualsCanonicalizing(['Bei Clara', 'Im Postfach'], array_column($h['mails'], 'subject'));
        self::assertSame([], $h['events']);
        $this->client->loginUser($this->anna);
        self::assertSame(['mails' => [], 'events' => []], $this->ok('GET', '/api/contacts/history?address=lisa@cafe.example'));
    }
}
