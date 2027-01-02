<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\MailAccount;
use App\Entity\MailRule;
use App\Mail\MailRules;
use App\Mail\MailService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Everyone for their own mailboxes, only the admin for shared ones. An admin without access learns nothing about the mails. */
#[Route('/api/mail')]
final class MailRuleController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly MailService $mail, private readonly MailRules $rules) {}

    #[Route('/rules', methods: ['GET'])]
    public function all(): JsonResponse
    {
        $out = [];
        foreach ($this->mail->accounts($this->me()) as $a) {
            if (!$a->isShared()) {
                $out[] = ['id' => $a->getId(), 'name' => $a->getName(), 'address' => $a->getAddress(), 'rules' => array_map(fn (MailRule $r) => $this->ruleJson($r), $this->rules->of($a))];
            }
        }

        return new JsonResponse($out);
    }

    #[Route('/{id}/rules', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function list(int $id): JsonResponse { return new JsonResponse(array_map(fn (MailRule $r) => $this->ruleJson($r), $this->rules->of($this->account($id)))); }

    #[Route('/{id}/rules/folders', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function folders(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $r->getSession()->save();
        try {
            return new JsonResponse(array_map(static fn (array $f) => array_intersect_key($f, ['path' => 1, 'name' => 1, 'parent' => 1, 'special' => 1]), $this->mail->gateway($a)->folders($a)));
        } catch (\Throwable) {
            return $this->fail('mail.login_failed', 502);
        }
    }

    #[Route('/{id}/rules', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function create(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $b = $this->body($r);
        $rule = new MailRule($a);
        $error = $this->apply($rule, $b);
        if (null !== $error) {
            return $this->fail($error);
        }
        $rule->setPosition(\count($this->rules->of($a)));
        $this->em->persist($rule);
        $this->em->flush();
        $moved = $this->after($a, $rule, $b);

        return new JsonResponse(['rule' => $this->ruleJson($rule), 'moved' => $this->mail->canUse($this->me(), $a) ? $moved : null]);
    }

    #[Route('/{id}/rules/{rid}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}', 'rid' => '\d{1,18}'])]
    public function update(int $id, int $rid, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $rule = $this->rule($a, $rid);
        $b = $this->body($r);
        if (isset($b['enabled'])) {
            $rule->setEnabled((bool) $b['enabled']);
        }
        if (isset($b['conditions']) || isset($b['target'])) {
            $error = $this->apply($rule, $b + ['conditions' => $rule->getConditions(), 'target' => $rule->getTarget(), 'markRead' => $rule->isMarkRead()]);
            if (null !== $error) {
                return $this->fail($error);
            }
        }
        $this->em->flush();
        $moved = $this->after($a, $rule, $b);

        return new JsonResponse(['rule' => $this->ruleJson($rule), 'moved' => $this->mail->canUse($this->me(), $a) ? $moved : null]);
    }

    #[Route('/{id}/rules/{rid}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}', 'rid' => '\d{1,18}'])]
    public function delete(int $id, int $rid): JsonResponse
    {
        $a = $this->account($id);
        $this->em->remove($this->rule($a, $rid));
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/{id}/rules/order', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function order(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $ids = array_map(static fn ($x) => (int) self::str($x), (array) ($this->body($r)['ids'] ?? []));
        foreach ($this->rules->of($a) as $rule) {
            $pos = array_search($rule->getId(), $ids, true);
            $rule->setPosition(false === $pos ? 999 : (int) $pos);
        }
        $this->em->flush();

        return new JsonResponse(array_map(fn (MailRule $x) => $this->ruleJson($x), $this->rules->of($a)));
    }

    #[Route('/{id}/rules/preview', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function preview(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        // Without access, even the count would reveal what is in the mails
        if (!$this->mail->canUse($this->me(), $a)) {
            return new JsonResponse(['count' => null, 'latest' => null]);
        }
        $rule = new MailRule($a);
        $rule->setConditions((array) ($this->body($r)['conditions'] ?? []));
        try {
            $hits = $this->rules->matching($a, $rule);
        } catch (\Throwable) {
            return $this->fail('mail.not_loaded', 502);
        }

        return new JsonResponse(['count' => \count($hits), 'latest' => $hits[0]['subject'] ?? null]);
    }

    /** @param array<string, mixed> $b */
    private function apply(MailRule $rule, array $b): ?string
    {
        $rule->setConditions((array) ($b['conditions'] ?? []));
        if ([] === $rule->getConditions()) {
            return 'rule.no_condition';
        }
        $target = trim(self::str($b['target'] ?? ''));
        if ('' === $target || 'INBOX' === $target) {
            return 'rule.no_folder';
        }
        $rule->setTarget(mb_substr($target, 0, 300));
        $rule->setMarkRead((bool) ($b['markRead'] ?? false));

        return null;
    }

    /** @param array<string, mixed> $b */
    private function after(MailAccount $a, MailRule $rule, array $b): int
    {
        try {
            $this->rules->run($a);

            return !empty($b['applyExisting']) && $rule->isEnabled() ? $this->rules->applyExisting($a, $rule) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return array<string, mixed> */
    private function ruleJson(MailRule $r): array
    {
        return ['id' => $r->getId(), 'conditions' => $r->getConditions(), 'target' => $r->getTarget(), 'markRead' => $r->isMarkRead(), 'enabled' => $r->isEnabled()] + ($this->mail->canUse($this->me(), $r->getAccount()) ? ['hits' => $r->getHits()] : []);
    }

    private function account(int $id): MailAccount
    {
        $a = $this->em->find(MailAccount::class, $id);
        if (!$a instanceof MailAccount || (!$this->mail->canUse($this->me(), $a) && !$this->rules->mayManage($this->me(), $a))) {
            throw $this->createNotFoundException();
        }
        if (!$this->rules->mayManage($this->me(), $a)) {
            throw $this->createAccessDeniedException();
        }

        return $a;
    }

    private function rule(MailAccount $a, int $rid): MailRule
    {
        $r = $this->em->find(MailRule::class, $rid);
        if (!$r instanceof MailRule || $r->getAccount() !== $a) {
            throw $this->createNotFoundException();
        }

        return $r;
    }
}
