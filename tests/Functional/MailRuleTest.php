<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\SharedAccess;
use App\Mail\DemoGateway;

final class MailRuleTest extends WorkspaceTestCase
{
    private function account(?Member $owner, string $kind = MailAccount::PROTECTED, string $addr = 'anna@firma.example'): MailAccount
    {
        $a = new MailAccount($owner, $kind, 'Büro', $addr, 'Anna');
        $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', $addr);
        $this->em()->persist($a);
        $this->em()->flush();
        static::getContainer()->get(DemoGateway::class)->reset($a);

        return $a;
    }

    private function put(MailAccount $a, string $subject, string $from): void
    {
        static::getContainer()->get(DemoGateway::class)->put($a, 'INBOX', ['from' => 'Absender', 'fromAddr' => $from, 'to' => [], 'cc' => [], 'subject' => $subject, 'date' => date(DATE_ATOM),
            'seen' => false, 'messageId' => bin2hex(random_bytes(4)).'@example.de', 'inReplyTo' => '', 'references' => [], 'html' => '<p>Text</p>', 'text' => 'Text', 'attachments' => []]);
    }

    /** @return list<string> subjects in the folder */
    private function subjects(MailAccount $a, string $folder): array
    {
        $out = [];
        foreach ($this->api('GET', '/api/mail/'.$a->getId().'/list?folder='.rawurlencode($folder))['threads'] as $t) {
            $out[] = $t['subject'];
        }
        sort($out);

        return $out;
    }

    public function testRuleSortsNewMailsAndOnRequestExistingOnes(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $id = $a->getId();
        $this->put($a, 'Alte Bestellung', 'shop@amazon.de');
        $this->client->loginUser($anna);
        $this->api('POST', "/api/mail/$id/folders", ['action' => 'create', 'path' => '', 'name' => 'Bestellungen']);

        $cond = [['f' => 'from', 'op' => 'ends', 'v' => ' @Amazon.de ']];
        self::assertSame(['count' => 1, 'latest' => 'Alte Bestellung'], $this->api('POST', "/api/mail/$id/rules/preview", ['conditions' => $cond]));
        $this->api('POST', "/api/mail/$id/rules", ['conditions' => [['f' => 'from', 'op' => 'ends', 'v' => '']], 'target' => 'Bestellungen']);
        self::assertSame(422, $this->httpStatus());
        $r = $this->api('POST', "/api/mail/$id/rules", ['conditions' => $cond, 'target' => 'Bestellungen', 'markRead' => true]);
        self::assertSame([[['f' => 'from', 'op' => 'ends', 'v' => '@amazon.de']], 0], [$r['rule']['conditions'], $r['moved']]);

        $this->put($a, 'Versandbestätigung', 'versand@amazon.de');
        $this->put($a, 'Angebot', 'kunde@example.de');
        self::assertSame(['Alte Bestellung', 'Angebot'], $this->subjects($a, 'INBOX'));
        $moved = $this->api('GET', "/api/mail/$id/list?folder=Bestellungen")['threads'];
        self::assertSame([['Versandbestätigung', true]], array_map(static fn ($t) => [$t['subject'], $t['seen']], $moved));

        $r = $this->api('PATCH', "/api/mail/$id/rules/".$r['rule']['id'], ['conditions' => $cond, 'target' => 'Bestellungen', 'markRead' => true, 'applyExisting' => true]);
        self::assertSame([1, 2], [$r['moved'], $r['rule']['hits']]);
        self::assertSame(['Angebot'], $this->subjects($a, 'INBOX'));

        $this->api('PATCH', "/api/mail/$id/rules/".$r['rule']['id'], ['enabled' => false]);
        $this->put($a, 'Noch eine', 'versand@amazon.de');
        self::assertSame(['Angebot', 'Noch eine'], $this->subjects($a, 'INBOX'));
    }

    public function testFirstMatchingRuleWinsAndFoldersCarryRules(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $id = $a->getId();
        $this->client->loginUser($anna);
        foreach (['Rechnungen', 'Telekom'] as $f) {
            $this->api('POST', "/api/mail/$id/folders", ['action' => 'create', 'path' => '', 'name' => $f]);
        }
        $tel = $this->api('POST', "/api/mail/$id/rules", ['conditions' => [['f' => 'from', 'op' => 'ends', 'v' => 'telekom.de']], 'target' => 'Telekom'])['rule'];
        $inv = $this->api('POST', "/api/mail/$id/rules", ['conditions' => [['f' => 'subject', 'op' => 'contains', 'v' => 'rechnung']], 'target' => 'Rechnungen'])['rule'];
        $this->api('POST', "/api/mail/$id/rules/order", ['ids' => [$inv['id'], $tel['id']]]);
        $this->put($a, 'Ihre Rechnung', 'info@telekom.de');
        $this->put($a, 'Tarifwechsel', 'info@telekom.de');
        self::assertSame([], $this->subjects($a, 'INBOX'));
        self::assertSame(['Ihre Rechnung'], $this->subjects($a, 'Rechnungen'));

        $this->api('POST', "/api/mail/$id/folders", ['action' => 'rename', 'path' => 'Telekom', 'name' => 'Telefon']);
        $all = $this->api('GET', '/api/mail/rules')[0]['rules'];
        self::assertSame(['Rechnungen', 'Telefon'], array_column($all, 'target'));
        $this->api('POST', "/api/mail/$id/folders", ['action' => 'delete', 'path' => 'Telefon']);
        self::assertSame(['Rechnungen'], array_column($this->api('GET', '/api/mail/rules')[0]['rules'], 'target'));
    }

    public function testSharedMailboxRulesAndFoldersOnlyForAdmin(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $info = $this->account(null, MailAccount::SHARED, 'info@firma.example');
        $own = $this->account($ben, MailAccount::PROTECTED, 'ben@firma.example');
        $this->em()->persist(new SharedAccess($info, $anna));
        $this->em()->persist(new SharedAccess($info, $ben));
        $this->em()->flush();
        $id = $info->getId();

        $this->client->loginUser($ben);
        $manage = array_column($this->api('GET', '/api/mail/accounts'), 'manage', 'address');
        self::assertSame(['ben@firma.example' => true, 'info@firma.example' => false], $manage);
        $this->api('POST', "/api/mail/$id/folders", ['action' => 'create', 'path' => '', 'name' => 'Anfragen']);
        self::assertSame(403, $this->httpStatus());
        $this->api('POST', "/api/mail/$id/rules", ['conditions' => [['f' => 'subject', 'op' => 'contains', 'v' => 'x']], 'target' => 'Archive']);
        self::assertSame(403, $this->httpStatus());
        self::assertSame(['ben@firma.example'], array_column($this->api('GET', '/api/mail/rules'), 'address'));

        $this->client->loginUser($anna);
        $this->api('POST', "/api/mail/$id/folders", ['action' => 'create', 'path' => '', 'name' => 'Anfragen']);
        self::assertSame(200, $this->httpStatus());
        $this->api('POST', "/api/mail/$id/rules", ['conditions' => [['f' => 'subject', 'op' => 'contains', 'v' => 'anfrage']], 'target' => 'Anfragen']);
        self::assertSame(200, $this->httpStatus());
        self::assertSame([], $this->ok('GET', '/api/mail/rules'));
        self::assertSame(['Anfragen'], array_column($this->ok('GET', "/api/mail/$id/rules"), 'target'));
        $this->api('POST', '/api/mail/'.$own->getId().'/rules/preview', ['conditions' => []]);
        self::assertSame(404, $this->httpStatus());
    }

    public function testEveryRuleAddressIsProtected(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');
        $info = $this->account(null, MailAccount::SHARED, 'info@firma.example');
        $own = $this->account($ben, MailAccount::PROTECTED, 'ben@firma.example');
        $access = new SharedAccess($info, $ben);
        $this->em()->persist($access);
        $this->em()->flush();
        $good = ['conditions' => [['f' => 'subject', 'op' => 'contains', 'v' => 'x']], 'target' => 'Archive'];
        $this->client->loginUser($ben);
        $mine = $this->ok('POST', '/api/mail/'.$own->getId().'/rules', $good)['rule']['id'];
        $this->client->loginUser($anna);
        $shared = $this->ok('POST', '/api/mail/'.$info->getId().'/rules', $good)['rule']['id'];
        $try = function (int $box, int $rule, int $status, string $who) use ($good): void {
            foreach ([['GET', '', null], ['GET', '/folders', null], ['POST', '', $good], ['PATCH', "/$rule", ['enabled' => false]], ['DELETE', "/$rule", null], ['POST', '/order', ['ids' => [$rule]]], ['POST', '/preview', $good]] as [$m, $u, $b]) {
                $this->api($m, "/api/mail/$box/rules$u", $b);
                self::assertSame($status, $this->httpStatus(), "$who: $m $u");
            }
        };
        $try((int) $own->getId(), $mine, 404, 'Admin');
        $this->client->loginUser($ben);
        $try((int) $info->getId(), $shared, 403, 'Mitglied mit Zugriff');
        foreach (['PATCH', 'DELETE'] as $m) {
            $this->api($m, '/api/mail/'.$own->getId().'/rules/'.$shared, 'PATCH' === $m ? ['enabled' => false] : null);
            self::assertSame(404, $this->httpStatus());
        }
        $this->em()->remove($this->em()->find(SharedAccess::class, $access->getId()) ?? throw new \LogicException());
        $this->em()->flush();
        $try((int) $info->getId(), $shared, 404, 'nach Entzug');
        $this->client->loginUser($clara);
        $try((int) $info->getId(), $shared, 404, 'ohne Zugriff');
        $try((int) $own->getId(), $mine, 404, 'fremd');
        self::assertSame([], $this->ok('GET', '/api/mail/rules'));
        $this->client->getCookieJar()->clear();
        $try((int) $info->getId(), $shared, 302, 'abgemeldet');
        $this->client->loginUser($anna);
        self::assertSame([[$shared, true]], array_map(static fn (array $r) => [$r['id'], $r['enabled']], $this->ok('GET', '/api/mail/'.$info->getId().'/rules')));
    }

    public function testAdminWithoutAccessLearnsNothing(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $info = $this->account(null, MailAccount::SHARED, 'info@firma.example');
        $this->em()->persist(new SharedAccess($info, $ben));
        $this->em()->flush();
        $id = $info->getId();
        $this->put($info, 'Kündigung Müller', 'mueller@example.de');
        $this->client->loginUser($anna);
        $cond = [['f' => 'subject', 'op' => 'contains', 'v' => 'kündigung']];
        self::assertSame(['count' => null, 'latest' => null], $this->ok('POST', "/api/mail/$id/rules/preview", ['conditions' => $cond]));
        $r = $this->ok('POST', "/api/mail/$id/rules", ['conditions' => $cond, 'target' => 'Archive', 'applyExisting' => true]);
        self::assertNull($r['moved']);
        self::assertArrayNotHasKey('hits', $r['rule']);
        self::assertSame([['path', 'name', 'parent', 'special']], array_values(array_unique(array_map(array_keys(...), $this->ok('GET', "/api/mail/$id/rules/folders")), SORT_REGULAR)));
        foreach (["/api/mail/$id/list", "/api/mail/$id/folders"] as $u) {
            $this->api('GET', $u);
            self::assertSame(404, $this->httpStatus());
        }
        $this->client->loginUser($ben);
        self::assertSame(['Kündigung Müller'], $this->subjects($info, 'Archive'));
    }
}
