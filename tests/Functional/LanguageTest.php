<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Calendar\Booking;
use App\Entity\BookingLink;
use App\Entity\Event;
use App\Entity\EventGuest;
use App\Entity\Member;

final class LanguageTest extends WorkspaceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setToday('2027-01-11 08:00');
    }

    private function html(string $url, string $browser = ''): string
    {
        $this->client->request('GET', $url, server: '' === $browser ? [] : ['HTTP_ACCEPT_LANGUAGE' => $browser]);
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    public function testBrowserDecidesUntilSomeoneChooses(): void
    {
        $this->member('anna');
        foreach (['de-AT,de;q=0.9,en;q=0.8' => 'de', 'en-US,en;q=0.9' => 'en', 'fr-FR,fr;q=0.9' => 'en', 'pl,de;q=0.5' => 'de'] as $browser => $lang) {
            self::assertStringContainsString('<html lang="'.$lang.'"', $this->html('/login', $browser), $browser);
        }
        self::assertStringContainsString('Sign in', $this->html('/login', 'en'));

        self::assertStringContainsString('<html lang="de"', $this->html('/login?lang=de', 'en'));
        self::assertStringContainsString('<html lang="de"', $this->html('/login', 'en'));
        self::assertStringContainsString('<html lang="de"', $this->html('/login?lang=xx', 'en'));
        self::assertStringContainsString('<html lang="de"', $this->html('/login?lang[]=en', 'en'));
    }

    public function testPersonChoosesAndServerFollows(): void
    {
        $this->refused(302, 'PUT', '/api/account/language', ['language' => 'en']);
        $anna = $this->member('anna');
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        self::assertStringContainsString('<html lang="de"', $this->html('/calendar', 'en'), 'The person counts, not the browser');
        $this->refused(422, 'POST', '/api/events', ['title' => '', 'day' => '2027-01-12', 'start' => 600, 'minutes' => 30], 'Der Termin braucht einen Titel.');
        foreach (['fr', '', null, ['en']] as $bad) {
            $this->refused(422, 'PUT', '/api/account/language', ['language' => $bad]);
        }

        $this->ok('PUT', '/api/account/language', ['language' => 'en']);
        self::assertStringContainsString('<html lang="en"', $this->html('/calendar'));
        $this->refused(422, 'POST', '/api/events', ['title' => '', 'day' => '2027-01-12', 'start' => 600, 'minutes' => 30], 'The event needs a title.');
        $this->em()->clear();
        self::assertSame(['en', 'de'], array_map(fn (Member $m) => $this->em()->find(Member::class, $m->getId())?->getLanguage(), [$anna, $ben]), 'only their own');
    }

    public function testNothingTranslatedIsStored(): void
    {
        $anna = $this->member('anna');
        $ben = $this->member('ben');
        $ben->setLanguage('en');
        $this->em()->flush();
        $this->client->loginUser($anna);
        $id = $this->ok('POST', '/api/events', ['title' => 'Planung', 'day' => '2027-01-12', 'start' => 600, 'minutes' => 60, 'with' => [$ben->getId()]])['id'];
        $this->ok('POST', '/api/events', ['title' => 'Geheim', 'day' => '2027-01-13', 'start' => 600, 'minutes' => 60, 'private' => true]);

        // Ben receives identifiers, his interface turns them into text
        $this->client->loginUser($ben);
        $r = $this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-01-18&with='.$anna->getId());
        self::assertSame('invited', $r['events'][0]['news']['kind']);
        $secret = array_values(array_filter($r['others'], static fn (array $o) => '2027-01-13' === $o['day']))[0];
        self::assertSame([null, true], [$secret['title'], $secret['busy']]);
        self::assertSame(['2027-01-01' => 'new_year'], array_intersect_key($this->ok('GET', '/api/calendar?from=2026-12-28&to=2027-01-04')['holidays'], ['2027-01-01' => 1]));
        $this->ok('POST', "/api/events/$id/decline", []);
        $this->client->loginUser($anna);
        self::assertSame('declined', $this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-01-18')['events'][0]['news']['kind']);
    }

    public function testGuestBooksInEnglishWithAGermanHost(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkHours(9 * 60, 17 * 60);
        $l = new BookingLink($anna);
        $l->setTitle('Erstberatung');
        $l->setKinds(['phone']);
        $l->setDuration(90);
        $l->setLead(0);
        $this->em()->persist($l);
        $this->em()->flush();
        $slots = static::getContainer()->get(Booking::class)->slots($l);
        $day = (string) array_key_first($slots);

        $page = $this->html('/book/'.$l->getToken(), 'en');
        self::assertStringContainsString('<html lang="en"', $page);
        self::assertStringContainsString('1.5 hours', $page);
        self::assertStringContainsString('Monday, 11 January', $page);
        self::assertStringContainsString('Erstberatung', $page, 'People\'s own content stays as it is');

        $this->html('/book/'.$l->getToken().'?lang=en&day='.$day.'&time='.$slots[$day][0]);
        $form = $this->client->getCrawler()->filter('form button[type=submit]')->form();
        $this->client->submit($form, ['first' => 'Lena', 'last' => 'Weber', 'email' => 'lena@beispiel.example', 'phone' => '']);
        self::assertStringContainsString('phone number', (string) $this->client->getResponse()->getContent());
        $this->client->submit($form, ['first' => 'Lena', 'last' => 'Weber', 'email' => 'lena@beispiel.example', 'phone' => '0221 123456']);
        $done = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<html lang="en"', $done);
        self::assertDoesNotMatchRegularExpression('/\b(?:Uhr|Termin|Januar|Montag|ruft)\b/', strip_tags($done));

        $this->em()->clear();
        $ev = $this->em()->getRepository(Event::class)->findOneBy([]);
        self::assertSame(['Erstberatung mit Lena Weber', 'Rückruf: 0221 123456'], [$ev?->getTitle(), $ev?->getLocation()], 'Anna sees it in her language');
        self::assertSame('en', $this->em()->getRepository(EventGuest::class)->findOneBy([])?->getLanguage(), 'Later emails to the guest stay English');
    }
}
