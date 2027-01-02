<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\MailAccount;
use App\Entity\MailSentBy;
use App\Entity\Member;
use App\Entity\TrustedSender;
use App\Mail\MailHistory;
use App\Mail\MailService;
use App\Mail\Signature;
use App\Mail\Busy;
use App\Mail\Providers;
use App\Mail\Refused;
use App\Mail\SharedBox;
use App\Mail\Threads;
use App\Entity\WorkspaceSettings;
use App\Service\Full;
use App\Service\Theme;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/mail')]
final class MailController extends ApiBase
{
    private const MANY = 500;
    private const PER_PAGE = 50;

    public function __construct(private readonly EntityManagerInterface $em, private readonly MailService $mail, private readonly \App\Contacts\ContactService $contacts, private readonly \App\Mail\MailRules $rules, private readonly SharedBox $shared, private readonly \App\Tasks\Origin $origin) {}


    #[Route('/accounts', methods: ['GET'])]
    public function accounts(): JsonResponse
    {
        return new JsonResponse(array_map(fn (MailAccount $a) => $this->accountJson($a), $this->mail->accounts($this->me())));
    }

    /** @return array<string, mixed> */
    private function accountJson(MailAccount $a): array
    {
        return [
            'id' => $a->getId(), 'name' => $a->getName(), 'address' => $a->getAddress(), 'displayName' => $a->getDisplayName(),
            'shared' => $a->isShared(), 'avatar' => $a->isShared() ? $a->getAvatar() : null, 'unread' => $a->getUnread(), 'error' => null === $a->getError() ? null : $this->say($a->getError()),
            'manage' => $this->rules->mayManage($this->me(), $a),
            'main' => $a->isMain(),
            'team' => $a->isShared() ? array_map(static fn (Member $m) => ['id' => $m->getId(), 'name' => $m->getName(), 'color' => $m->getColor(), 'avatar' => $m->getAvatar()], $this->mail->team($a)) : [],
        ];
    }

    /** Fetched separately because it may contain a logo; for=mail prepares it for a new message */
    #[Route('/{id}/signature', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function signature(int $id, Request $r): JsonResponse
    {
        $s = $this->mail->signature($this->account($id), $this->me());

        return new JsonResponse('mail' === $r->query->get('for') ? ['mail' => Signature::mail($s)] : ['html' => Signature::html($s)]);
    }

    #[Route('/detect', methods: ['GET'])]
    public function detect(Request $r): JsonResponse
    {
        // Unknown provider: null (JsonResponse would turn null into {})
        return new JsonResponse(json_encode(Providers::detect((string) $r->query->get('address'))), json: true);
    }


    #[Route('/{id}/folders', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function folders(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $this->onlyApp($r);
        $r->getSession()->save();
        try {
            $f = $this->mail->gateway($a)->folders($a);
            $a->ok();
            foreach ($f as $i => $x) {
                if ('in' !== $x['special']) {
                    continue;
                }
                // In a shared mailbox, what nobody has taken over yet counts (SharedBox::inbox)
                $a->isShared() ? $f[$i]['unread'] = $a->getUnread() : $a->setUnread($x['unread']);
            }
            $this->em->flush();
        } catch (\Throwable) {
            $a->fail('mail.login_failed');
            $this->em->flush();

            return $this->fail('mail.login_failed', 502);
        }

        return self::out($f);
    }

    #[Route('/{id}/folders', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function folderAction(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        if (!$this->rules->mayManage($this->me(), $a)) {
            return $this->fail('mail.admin_folders', 403);
        }
        $b = $this->body($r);
        $g = $this->mail->gateway($a);
        $path = (string) ($b['path'] ?? '');
        $name = trim(self::str($b['name'] ?? ''));
        if (preg_match('/[\x00-\x1F\x7F]/', $name.$path)) {
            return $this->fail('mail.bad_folder');
        }
        $at = array_find($g->folders($a), static fn (array $f) => $f['path'] === $path);
        try {
            if ('create' === ($b['action'] ?? '') && '' !== $name) {
                $g->createFolder($a, $g->child($a, $path, $name));
            } elseif (null !== $at && '' === $at['special'] && 'rename' === ($b['action'] ?? '') && '' !== $name) {
                $new = $g->child($a, $at['parent'], $name);
                $g->renameFolder($a, $path, $new);
                $this->rules->folderRenamed($a, $path, $new);
            } elseif (null !== $at && '' === $at['special'] && 'delete' === ($b['action'] ?? '')) {
                $this->deleteFolder($a, $path);
                $this->rules->folderDeleted($a, $path);
            }
        } catch (\Throwable) {
            return $this->fail('mail.failed', 502);
        }
        $this->em->flush();

        return self::out($g->folders($a));
    }

    private function deleteFolder(MailAccount $a, string $path): void
    {
        $g = $this->mail->gateway($a);
        $trash = $this->mail->special($a, 'tr');
        foreach ($g->folders($a) as $f) {
            if (($f['path'] === $path || str_starts_with($f['path'], $path.'/') || str_starts_with($f['path'], $path.'.')) && null !== $trash) {
                $uids = array_column($g->list($a, $f['path'], 1, 10000, 'all', '')['items'], 'uid');
                if ($uids) {
                    $g->move($a, $f['path'], $uids, $trash);
                }
            }
        }
        $g->deleteFolder($a, $path);
    }


    #[Route('/{id}/list', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function list(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $this->onlyApp($r);
        $r->getSession()->save();
        $folder = (string) $r->query->get('folder', 'INBOX');
        $filter = (string) $r->query->get('filter', 'all');
        try {
            // Sort right when the inbox is opened, not only at the next fetch
            if ('INBOX' === $folder && 1 === $r->query->getInt('page', 1)) {
                $this->rules->run($a);
            }
            $g = $this->mail->gateway($a);
            $page = max(1, $r->query->getInt('page', 1));
            if ($a->isShared() && $r->query->getBoolean('done')) {
                $res = $g->list($a, $this->mail->archive($a), $page, self::PER_PAGE, 'all', '');
                $threads = $this->shared->finished($a, Threads::group($res['items']), $this->me());
            } elseif ($a->isShared() && 'INBOX' === $folder) {
                // Grouping into open, mine and others' needs all of them, not just one page
                $whole = 'all' === $filter && 1 === $page;
                $load = fn () => $g->list($a, $folder, $page, SharedBox::INBOX, $filter, '');
                $in = $this->shared->inbox($a, Threads::group(($res = $load())['items']), $this->me(), $whole);
                if ($in['back']) {
                    $in = $this->shared->inbox($a, Threads::group(($res = $load())['items']), $this->me(), $whole);
                }
                $threads = $in['threads'];
                $this->em->flush();

                return self::out(['threads' => $this->readable($threads), 'total' => $res['total'], 'perPage' => SharedBox::INBOX] + ($whole ? ['open' => $in['open']] : []));
            } else {
                $res = $g->list($a, $folder, $page, self::PER_PAGE, $filter, '');
                // Drafts are listed singly, even if two reply to the same mail
                $threads = $folder === $this->mail->special($a, 'dr') ? array_map(static fn (array $m) => ['thread' => md5('draft'.$m['uid'])] + Threads::group([$m])[0], $res['items']) : Threads::group($res['items']);
            }
        } catch (\Throwable) {
            return $this->fail('mail.not_loaded', 502);
        }

        return self::out(['threads' => $this->readable($threads), 'total' => $res['total'], 'perPage' => self::PER_PAGE]);
    }

    /** One mailbox per request, so a slow mail server does not hold up the hits of the others. */
    #[Route('/{id}/search', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function search(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $this->onlyApp($r);
        $q = trim(self::str($r->query->get('q')));
        // Here and in the other read paths: otherwise the session lock makes the person's next request wait for the mail server
        $r->getSession()->save();
        if (mb_strlen($q) < 2) {
            return new JsonResponse(['threads' => [], 'more' => false]);
        }
        $g = $this->mail->gateway($a);
        try {
            $folders = array_values(array_filter($g->folders($a), static fn (array $f) => !\in_array($f['special'], ['sp', 'tr'], true)));
        } catch (\Throwable) {
            return $this->fail('mail.login_failed', 502);
        }
        $order = ['in' => 0, 'se' => 1, 'ar' => 2, '' => 3, 'dr' => 4];
        usort($folders, static fn (array $x, array $y) => ($order[$x['special']] ?? 3) <=> ($order[$y['special']] ?? 3));
        $hits = [];
        $more = false;
        $start = microtime(true);
        foreach ($folders as $f) {
            if (\count($hits) >= self::PER_PAGE || microtime(true) - $start > 8) {
                $more = true;
                break;
            }
            try {
                $res = $g->list($a, $f['path'], 1, self::PER_PAGE, 'all', $q);
            } catch (\Throwable) {
                continue;
            }
            $more = $more || $res['total'] > self::PER_PAGE;
            foreach ('dr' === $f['special'] ? array_map(static fn (array $m) => ['thread' => md5('draft'.$m['uid'])] + Threads::group([$m])[0], $res['items']) : Threads::group($res['items']) as $t) {
                $hits[$t['thread']] ??= $t + ['acct' => $a->getId(), 'folder' => $f['path'], 'special' => $f['special'], 'folderName' => $f['name']];
            }
        }

        return self::out(['threads' => $this->readable(array_values($hits)), 'more' => $more]);
    }

    #[Route('/{id}/thread', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function thread(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $this->onlyApp($r);
        $r->getSession()->save();
        $g = $this->mail->gateway($a);
        $folder = (string) $r->query->get('folder', 'INBOX');
        $uids = self::uids(explode(',', self::str($r->query->get('uids'))));
        $images = $r->query->getBoolean('images');
        $peek = $r->query->getBoolean('peek');
        $trusted = array_map(static fn (TrustedSender $t) => $t->getAddress(), $this->em->getRepository(TrustedSender::class)->findBy(['member' => $this->me()]));
        $msgs = [];
        foreach ($uids as $uid) {
            $m = $g->message($a, $folder, $uid, !$peek);
            if (null !== $m) {
                $m['folder'] = $folder;
                $msgs[] = $m;
            }
        }
        if (!$msgs) {
            return $this->fail('mail.gone', 404);
        }
        $key = $this->threadKey($r->query->get('thread')) ?? Threads::key($msgs[0]);
        $sent = $this->mail->special($a, 'se');
        if (null !== $sent && $sent !== $folder) {
            try {
                $found = $g->findBySubject($a, $sent, Threads::normSubject($msgs[0]['subject']));
            } catch (\Throwable) {
                // Without the own replies the mail is still readable
                $found = [];
            }
            foreach ($found as $s) {
                if (Threads::belongs($s, $msgs, $key)) {
                    $full = $g->message($a, $sent, (int) $s['uid'], false);
                    if (null !== $full) {
                        $full['folder'] = $sent;
                        $msgs[] = $full;
                    }
                }
            }
        }
        usort($msgs, static fn ($x, $y) => strcmp($x['date'], $y['date']));
        $sentBy = [];
        if ($a->isShared()) {
            foreach ($this->em->getRepository(MailSentBy::class)->findBy(['account' => $a, 'messageId' => array_column($msgs, 'messageId')]) as $s) {
                $sentBy[$s->getMessageId()] = $s->getMember()?->getId();
            }
        }
        $out = [];
        $blocked = 0;
        foreach ($msgs as $m) {
            // The frame fetches the content itself (messageBody)
            $blocked += $images || ($m['real'] && \in_array($m['fromAddr'], $trusted, true)) ? 0 : MailService::external($m['html']);
            unset($m['text'], $m['html']);
            // Only what lies in the sent folder is ours. Anyone can write any sender and message ID into a mail we receive.
            $m['own'] = $m['folder'] === $sent;
            $m['sentBy'] = $m['own'] ? $sentBy[$m['messageId']] ?? null : null;
            $out[] = $m;
        }
        $last = $msgs[\count($msgs) - 1];
        $state = $a->isShared() ? $this->shared->one($a, $key, $this->me(), $last['folder'] === $sent, !$peek) : null;
        $this->em->flush();

        return self::out(['thread' => $key, 'messages' => $this->readable($out), 'blocked' => $blocked, 'trusted' => $msgs[0]['real'] && \in_array($msgs[0]['fromAddr'], $trusted, true),
            // Allowed, but this time it is not confirmed that it really comes from there
            'unsure' => !$msgs[0]['real'] && \in_array($msgs[0]['fromAddr'], $trusted, true), 'state' => $state, 'links' => $this->origin->links($a, array_column($out, 'messageId'), $this->me())]);
    }

    #[Route('/{id}/links', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function links(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);

        return new JsonResponse($this->origin->links($a, \array_slice(self::texts($this->body($r)['messages'] ?? []), 0, 200), $this->me()));
    }

    #[Route('/{id}/find', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function find(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $this->onlyApp($r);
        $r->getSession()->save();
        try {
            $t = $this->mail->find($a, self::str($r->query->get('message')));
        } catch (\Throwable) {
            return $this->fail('mail.not_loaded', 502);
        }

        return null === $t ? $this->fail('mail.gone', 404) : self::out($this->readable([$t])[0] + ['acct' => $a->getId()]);
    }

    /** Message content as its own page for a sandboxed frame (no scripts, images only once allowed) */
    #[Route('/{id}/body', name: 'mail_body', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function messageBody(int $id, Request $r): Response
    {
        $a = $this->account($id);
        $r->getSession()->save();
        $folder = (string) $r->query->get('folder');
        $uid = $r->query->getInt('uid');
        $m = $this->mail->gateway($a)->message($a, $folder, $uid, false, data: true);
        if (null === $m) {
            throw $this->createNotFoundException();
        }
        // "Always load" is for the sender, not for anyone who claims that name
        $trusted = $m['real'] && null !== $this->em->getRepository(TrustedSender::class)->findOneBy(['member' => $this->me(), 'address' => $m['fromAddr']]);
        $allow = $r->query->getBoolean('images') || $trusted;
        $pictures = MailService::pictures($m);
        unset($m['attachments']);
        $words = ['one' => $this->say('mail.earlier_one'), 'many' => $this->say('mail.earlier_many'), 'less' => $this->say('mail.earlier_less'), 'signature' => $this->say('mail.signature')];
        $html = match (true) {
            isset($m['problem']) => '<p>'.htmlspecialchars($this->say($m['problem'])).'</p>',
            '' !== $m['html'] => $this->shown($this->mail->sanitize($m['html'], $allow, $pictures, true), $words, $m['text']),
            default => MailHistory::text($m['text'], $words),
        };
        $dark = $r->query->getBoolean('dark');
        $page = '<!doctype html><html lang="'.$this->me()->getLanguage().'"><head><meta charset="utf-8"><meta name="robots" content="noindex"><base target="_blank"><style>'.($dark ? ':root{color-scheme:dark}' : ':root{color-scheme:light}')
            .'html{-webkit-text-size-adjust:100%;text-size-adjust:100%}html,body{margin:0;padding:0;background:transparent;overflow:hidden}body{font:14.5px/1.55 system-ui,-apple-system,"Segoe UI",Ubuntu,sans-serif;color:'.($dark ? '#e6e5e1' : '#1b1b1a').';overflow-wrap:anywhere}'
            .'img{max-width:100%;height:auto}img[data-blocked]{display:none}a{color:'.Theme::vars($this->em->find(WorkspaceSettings::class, 1)?->getAccent() ?? Theme::DEFAULT)[$dark ? 'dark' : 'light']['--accent-ink'].'}table{max-width:100%}pre{white-space:pre-wrap}'
            .self::historyCss($dark)
            .'</style></head><body>'.$html; // no closing tags: keeps the Symfony debug toolbar out
        $resp = new Response($page, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'private, no-store']);
        $resp->headers->set('Content-Security-Policy', "default-src 'none'; img-src data: ".($allow ? 'https: http:' : '')."; style-src 'unsafe-inline'; font-src data:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
        $resp->headers->set('X-Frame-Options', 'SAMEORIGIN');

        return $resp;
    }

    /**
     * @param array{html: string, blocked: int, cut: bool}                       $clean
     * @param array{one: string, many: string, less: string, signature: string} $words
     */
    private function shown(array $clean, array $words, string $plain): string
    {
        return $clean['cut'] ? $clean['html'].'<p>'.htmlspecialchars($this->say('mail.cut')).'</p>' : MailHistory::html($clean['html'], $words, $plain);
    }

    private static function historyCss(bool $dark): string
    {
        [$line, $muted, $card, $avBg, $avFg] = $dark ? ['#34342f', '#a29e96', '#1d1d1b', '#2e2e2b', '#cfcbc3'] : ['#e6e3de', '#77736c', '#f7f6f4', '#ebe8e3', '#5f5b54'];

        return 'blockquote{margin:8px 0;padding-left:12px;border-left:3px solid '.$line.';color:'.$muted.'}'
            .'.ws-sig{margin-top:14px;padding-top:10px;border-top:1px solid '.$line.';color:'.$muted.';font-size:13px;line-height:1.5}'
            .'details.ws-hist{margin-top:16px}'
            .'.ws-hist>summary{display:inline-flex;align-items:center;gap:6px;height:28px;padding:0 12px;border:1px solid '.$line.';border-radius:14px;color:'.$muted.';font-size:12.5px;cursor:pointer;list-style:none;user-select:none}'
            .'.ws-hist>summary::-webkit-details-marker,.ws-qsig>summary::-webkit-details-marker{display:none}'
            .'.ws-hist>summary::before{content:"\\2022\\2022\\2022";letter-spacing:1px;font-size:9px}'
            .'.ws-hist[open]>summary::before{content:none}'
            .'.ws-less{display:none}.ws-hist[open] .ws-less{display:inline}.ws-hist[open] .ws-more{display:none}'
            .'.ws-card{margin-top:10px;padding:10px 14px;border:1px solid '.$line.';border-radius:10px;background:'.$card.'}'
            .'.ws-head{display:flex;align-items:center;gap:8px;margin-bottom:6px;font-size:13px;min-width:0}'
            .'.ws-head b{font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}'
            .'.ws-av{width:22px;height:22px;border-radius:50%;background:'.$avBg.';color:'.$avFg.';display:inline-flex;align-items:center;justify-content:center;font-size:11px;font-weight:600;flex:none}'
            .'.ws-date{margin-left:auto;padding-left:8px;color:'.$muted.';font-size:12px;white-space:nowrap}'
            .'.ws-body{font-size:13.5px}'
            .'.ws-qsig{margin-top:6px;color:'.$muted.';font-size:12.5px;line-height:1.5}'
            .'.ws-qsig>summary{display:inline-block;font-size:12px;cursor:pointer;list-style:none;user-select:none}'
            .'.ws-qsig>summary::after{content:" \\203A"}.ws-qsig[open]>summary::after{content:" \\2039"}'
            .'@media print{.ws-hist>summary{display:none}}';
    }

    #[Route('/{id}/attachment', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function attachment(int $id, Request $r): Response
    {
        $a = $this->account($id);
        $r->getSession()->save();
        $att = $this->mail->gateway($a)->attachment($a, (string) $r->query->get('folder'), $r->query->getInt('uid'), $r->query->getInt('index'));
        if (null === $att) {
            throw $this->createNotFoundException();
        }
        $resp = new Response($att['data'], 200, ['Cache-Control' => 'private, no-store']);
        $inline = $r->query->getBoolean('view') && \in_array($att['mime'], self::VIEWABLE, true);
        $resp->headers->set('Content-Type', $att['mime'] ?: 'application/octet-stream');
        self::fileHeaders($resp, $att['name'] ?: $this->say('mail.attachment'), $att['mime'], $inline);

        return $resp;
    }

    #[Route('/{id}/action', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function action(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $g = $this->mail->gateway($a);
        $b = $this->body($r);
        $folder = (string) ($b['folder'] ?? 'INBOX');
        $uids = self::uids($b['uids'] ?? []);
        $act = (string) ($b['action'] ?? '');
        $role = ['archive' => 'ar', 'spam' => 'sp', 'trash' => 'tr', 'inbox' => 'in'][$act] ?? null;
        $moved = ['folder' => null, 'uids' => []];
        try {
            if ('read' === $act || 'unread' === $act) {
                $g->setSeen($a, $folder, $uids, 'read' === $act);
            } elseif ('delete' === $act) {
                $g->delete($a, $folder, $uids);
            } elseif ('move' === $act || null !== $role) {
                $target = 'move' === $act ? (string) $b['target'] : ($this->mail->special($a, (string) $role) ?? ('inbox' === $act ? 'INBOX' : throw new \RuntimeException('folder missing')));
                $moved = ['folder' => $target, 'uids' => $g->move($a, $folder, $uids, $target)];
            } else {
                throw new \RuntimeException('unknown action');
            }
        } catch (\Throwable) {
            return $this->fail('mail.failed', 502);
        }

        return new JsonResponse(['ok' => true, 'moved' => $moved]);
    }

    /**
     * Shared mailbox: take over (take), release (free), done (done), reopen (reopen).
     * items: thread, folder and uids per conversation. The response can be sent back unchanged with do = undo.
     */
    #[Route('/{id}/case', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function case(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        if (!$a->isShared()) {
            throw $this->createNotFoundException();
        }
        $b = $this->body($r);
        $do = self::str($b['do'] ?? '');
        $out = [];
        try {
            foreach (\is_array($b['items'] ?? null) ? \array_slice($b['items'], 0, self::MANY) : [] as $x) {
                $key = $this->threadKey(\is_array($x) ? $x['thread'] ?? null : null);
                if (null === $key) {
                    return $this->fail('mail.gone', 404);
                }
                if ('undo' === $do) {
                    $this->shared->undo($a, $key, $this->me(), ['moved' => \is_array($x['moved'] ?? null) ? ['uids' => self::uids($x['moved']['uids'] ?? [])] + $x['moved'] : []] + $x);
                } else {
                    $out[] = $this->shared->act($a, $key, $do, $this->me(), self::str($x['folder'] ?? '') ?: 'INBOX', self::uids($x['uids'] ?? []));
                }
                $this->em->flush();
            }
        } catch (Busy $e) {
            return $this->fail('mail.busy', 409, ['%name%' => $e->who]);
        } catch (\Throwable) {
            return $this->fail('mail.failed', 502);
        }

        return new JsonResponse(['items' => $out]);
    }

    #[Route('/trust', methods: ['POST'])]
    public function trust(Request $r): JsonResponse
    {
        $addr = mb_strtolower(trim((string) ($this->body($r)['address'] ?? '')));
        if ('' !== $addr && null === $this->em->getRepository(TrustedSender::class)->findOneBy(['member' => $this->me(), 'address' => $addr])) {
            $this->em->persist(new TrustedSender($this->me(), $addr));
            $this->em->flush();
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/trust', methods: ['GET'])]
    public function trusted(): JsonResponse
    {
        return new JsonResponse(array_map(static fn (TrustedSender $t) => ['id' => $t->getId(), 'address' => $t->getAddress()], $this->em->getRepository(TrustedSender::class)->findBy(['member' => $this->me()])));
    }

    #[Route('/trust/{tid}', methods: ['DELETE'], requirements: ['tid' => '\d{1,18}'])]
    public function untrust(int $tid): JsonResponse
    {
        $t = $this->em->getRepository(TrustedSender::class)->findOneBy(['id' => $tid, 'member' => $this->me()]);
        if ($t) {
            $this->em->remove($t);
            $this->em->flush();
        }

        return new JsonResponse(['ok' => true]);
    }


    #[Route('/upload', methods: ['POST'])]
    public function upload(Request $r): JsonResponse
    {
        $f = $r->files->get('file');
        if (null === $f || !$f->isValid()) {
            return $this->fail('mail.upload_failed', 413, ['%mb%' => self::uploadLimit(MailService::MAX_FILE)]);
        }
        if ($f->getSize() > MailService::MAX_FILE) {
            return $this->fail('mail.too_big', 413);
        }
        try {
            return new JsonResponse($this->mail->storeUpload($this->me(), (string) file_get_contents($f->getPathname()), $f->getClientOriginalName(), $f->getClientMimeType()));
        } catch (Full $e) {
            return $this->fail($e->getMessage(), 413, ['%mb%' => (string) $e->mb]);
        }
    }

    #[Route('/upload', methods: ['DELETE'])]
    public function dropUploads(Request $r): JsonResponse
    {
        $this->mail->release($this->me(), \array_slice(self::texts($this->body($r)['ids'] ?? []), 0, 100), true);

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/{id}/send', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function send(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $b = $this->body($r);
        $list = static fn ($v) => array_values(array_filter(array_map('trim', \is_array($v) ? $v : explode(',', (string) $v))));
        $to = $list($b['to'] ?? []);
        if (!$to) {
            return $this->fail('mail.no_recipient');
        }
        foreach ([...$to, ...$list($b['cc'] ?? []), ...$list($b['bcc'] ?? [])] as $x) {
            $addr = preg_match('/<([^>]+)>/', $x, $m) ? $m[1] : $x;
            if (!filter_var(trim($addr), FILTER_VALIDATE_EMAIL)) {
                return $this->fail('mail.bad_address', 422, ['%address%' => $x]);
            }
        }
        $key = $a->isShared() ? $this->threadKey($b['thread'] ?? null) : null;
        try {
            null !== $key && $this->shared->mayWrite($a, $key, $this->me());
        } catch (Busy $e) {
            return $this->fail('mail.busy', 409, ['%name%' => $e->who]);
        }
        try {
            $res = $this->mail->send($a, $this->me(), [
                'to' => $to, 'cc' => $list($b['cc'] ?? []), 'bcc' => $list($b['bcc'] ?? []),
                'subject' => trim((string) ($b['subject'] ?? '')), 'html' => (string) ($b['html'] ?? ''),
                'inReplyTo' => self::str($b['inReplyTo'] ?? ''), 'references' => self::texts($b['references'] ?? []), 'attachments' => self::texts($b['attachments'] ?? []),
            ]);
        } catch (\UnexpectedValueException) {
            return $this->fail('mail.attachment_gone', 409);
        } catch (Refused $e) {
            return $this->fail($e->getMessage(), 422, ['%why%' => $e->why]);
        } catch (Full $e) {
            return $this->fail($e->getMessage(), 413, ['%mb%' => (string) $e->mb]);
        }
        $this->mail->release($this->me(), self::texts($b['attachments'] ?? []), false);
        // The mail is already out: a failure while remembering contacts must not be reported as a sending error
        try {
            $this->contacts->collect($this->me(), $a, array_map(static fn ($x) => preg_match('/^\s*"?([^"<]*)"?\s*<([^>]+)>/', $x, $m) ? ['name' => trim($m[1]), 'addr' => $m[2]] : ['name' => '', 'addr' => $x], [...$to, ...$list($b['cc'] ?? []), ...$list($b['bcc'] ?? [])]));
        } catch (\Throwable) {
        }
        if (null !== $key) {
            $this->shared->replied($a, $key, $this->me());
            if (!empty($b['done'])) {
                try {
                    $this->shared->act($a, $key, 'done', $this->me(), 'INBOX', self::uids($b['uids'] ?? []));
                } catch (\Throwable) {
                    $res['error'] = 'mail.not_done';
                }
            }
            $this->em->flush();
        }

        return new JsonResponse(isset($res['error']) ? ['error' => $this->say($res['error'])] + $res : $res);
    }

    #[Route('/{id}/draft', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function draft(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $b = $this->body($r);
        $g = $this->mail->gateway($a);
        $drafts = $this->mail->special($a, 'dr');
        if (null === $drafts) {
            return $this->fail('mail.no_drafts', 409);
        }
        try {
            $msgId = $this->mail->appendDraft($a, $drafts, $this->me(), [
                'to' => self::texts($b['to'] ?? []), 'cc' => self::texts($b['cc'] ?? []), 'bcc' => self::texts($b['bcc'] ?? []),
                'subject' => trim(self::str($b['subject'] ?? '')), 'html' => self::str($b['html'] ?? ''),
                'inReplyTo' => self::str($b['inReplyTo'] ?? ''), 'references' => self::texts($b['references'] ?? []), 'attachments' => self::texts($b['attachments'] ?? []),
                'mode' => self::str($b['mode'] ?? ''), 'thread' => $this->threadKey($b['thread'] ?? null) ?? '', 'uids' => array_values(array_filter((array) ($b['uids'] ?? []), \is_int(...))),
            ]);
        } catch (\UnexpectedValueException) {
            return $this->fail('mail.attachment_gone', 409);
        } catch (Full $e) {
            return $this->fail($e->getMessage(), 413, ['%mb%' => (string) $e->mb]);
        }
        if (!empty($b['uid'])) {
            // The previous version may have been deleted elsewhere in the meantime
            try {
                $g->delete($a, $drafts, [(int) $b['uid']]);
            } catch (\Throwable) {
            }
        }
        $uid = null;
        foreach ($g->list($a, $drafts, 1, 20, 'all', '')['items'] as $m) {
            if ($m['messageId'] === $msgId) {
                $uid = $m['uid'];
            }
        }
        return new JsonResponse(['uid' => $uid, 'folder' => $drafts]);
    }

    #[Route('/{id}/draft', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function dropDraft(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $drafts = $this->mail->special($a, 'dr');
        if (null !== $drafts && $r->query->getInt('uid') > 0) {
            $this->mail->gateway($a)->delete($a, $drafts, [$r->query->getInt('uid')]);
        }

        return new JsonResponse(['ok' => true]);
    }

    /** files: take attachments along (forward, draft); they then count as uploaded. */
    #[Route('/{id}/source', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function source(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $r->getSession()->save();
        $b = $this->body($r);
        $folder = self::str($b['folder'] ?? '');
        $uid = (int) ($b['uid'] ?? 0);
        $g = $this->mail->gateway($a);
        $m = $g->message($a, $folder, $uid, false, data: true);
        if (null === $m) {
            return $this->fail('mail.gone', 404);
        }
        $files = [];
        foreach (!empty($b['files']) ? $m['attachments'] : [] as $att) {
            if (!$att['inline']) {
                try {
                    $files[] = $this->mail->storeUpload($this->me(), $att['data'], $att['name'] ?: $this->say('mail.attachment'), $att['mime'], true);
                } catch (Full $e) {
                    return $this->fail($e->getMessage(), 413, ['%mb%' => (string) $e->mb]);
                }
            }
        }

        if (isset($m['problem'])) {
            return $this->fail($m['problem'], 409);
        }

        return self::out(['html' => $this->mail->editable($m), 'files' => $files, 'subject' => $m['subject']] + ($folder === $this->mail->special($a, 'dr') ? ['draft' => MailService::draftOf($m)] : []));
    }


    /** mode: lock (start), beat (still writing), unlock (finished; with free, open again if nothing was written) */
    #[Route('/{id}/lock', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function lock(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $b = $this->body($r);
        $key = $this->threadKey($b['thread'] ?? null);
        if (!$a->isShared() || null === $key) {
            throw $this->createNotFoundException();
        }
        $took = false;
        try {
            'unlock' === ($b['mode'] ?? 'lock') ? $this->shared->stopReply($a, $key, $this->me(), !empty($b['free'])) : $took = $this->shared->startReply($a, $key, $this->me());
        } catch (Busy $e) {
            return $this->fail('mail.busy', 409, ['%name%' => $e->who]);
        }
        $this->em->flush();

        return new JsonResponse(['took' => $took, 'by' => $this->shared->one($a, $key, $this->me(), false, false)['by']]);
    }

    /** @return list<int> */
    private static function uids(mixed $v): array { return \array_slice(array_values(array_unique(array_filter(array_map(static fn ($x) => (int) self::str($x), \is_array($v) ? $v : []), static fn (int $x) => $x > 0))), 0, self::MANY); }

    /** @return list<string> */
    private static function texts(mixed $v): array { return array_values(array_filter(array_map(static fn ($x) => \is_string($x) ? trim($x) : '', \is_array($v) ? $v : []))); }

    private function threadKey(mixed $v): ?string { return \is_string($v) && preg_match('/^[a-f0-9]{32}$/', $v) ? $v : null; }

    /**
     * Unreadable mails appear in the list with a note, so they can be deleted.
     *
     * @param list<array<string, mixed>> $list
     *
     * @return list<array<string, mixed>>
     */
    private function readable(array $list): array
    {
        return array_map(fn (array $m) => isset($m['problem']) && '' === $m['subject'] ? ['subject' => $this->say($m['problem'])] + $m : $m, $list);
    }

    /** The content comes from other people's mails: one broken character must never cost the whole response */
    private static function out(mixed $d): JsonResponse
    {
        return (new JsonResponse())->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_INVALID_UTF8_SUBSTITUTE)->setData($d);
    }

    /**
     * These queries have effects (mark read, sort, count). An image in a mail must not trigger them,
     * and an image cannot send a custom header.
     */
    private function onlyApp(Request $r): void
    {
        if ('1' !== $r->headers->get('X-Workspace')) {
            throw $this->createAccessDeniedException();
        }
    }

    private function account(int $id): MailAccount
    {
        $a = $this->em->find(MailAccount::class, $id);
        if (!$a instanceof MailAccount || !$this->mail->canUse($this->me(), $a)) {
            throw $this->createNotFoundException();
        }

        return $a;
    }
}
