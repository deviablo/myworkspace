<?php

declare(strict_types=1);

namespace App\Mail;

use Dom\Document;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Collapses the quoted history into one card per message and sets signatures apart.
 * Works on already sanitised HTML and needs no scripts (<details>).
 */
final class MailHistory
{
    private const ATTRIBUTION = '/(schrieb|wrote|a écrit|escribió|scrisse|schreef)\b.{0,120}:\s*$|:\s*$/iu';
    private const OUTLOOK = '/^\s*-{2,}\s*(Original Message|Ursprüngliche Nachricht|Originalnachricht)\s*-{2,}\s*$/iu';
    private const MAX_TRAIL = 1200;   // more text after the quote: an inline reply, do not collapse
    private const MAX_SIG = 1500;
    /** How deep quotes are resolved. Without a limit, a single mail could keep the server busy. */
    private const MAX_DEPTH = 15;

    /**
     * @param array{one: string, many: string, less: string, signature: string} $words labels in the person's language, %n% = count
     * @param string                                                            $plain the same mail as plain text, if it contains one
     */
    public static function html(string $html, array $words, string $plain = ''): string
    {
        $doc = HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', LIBXML_NOERROR | LIBXML_COMPACT);
        $body = $doc->body;
        if (null === $body) {
            return $html;
        }
        // A mail cannot fake our own classes
        foreach ($body->querySelectorAll('[class*="ws-"]') as $el) {
            $el->removeAttribute('class');
        }
        $cards = self::history($body, $words);
        self::signature($body);
        if (null === $body->querySelector('.ws-sig') && self::mark($body, $plain)) {
            self::signature($body);
        }
        if ([] !== $cards) {
            $n = \count($cards);
            $details = self::el($doc, 'details', 'ws-hist');
            $summary = self::el($doc, 'summary');
            $summary->append(self::el($doc, 'span', 'ws-more', str_replace('%n%', (string) $n, 1 === $n ? $words['one'] : $words['many'])), self::el($doc, 'span', 'ws-less', $words['less']));
            $details->append($summary, ...$cards);
            $body->append($details);
        }

        return $body->innerHTML;
    }

    /**
     * @param array{one: string, many: string, less: string, signature: string} $words
     */
    public static function text(string $text, array $words): string
    {
        $lines = preg_split('/\r\n|\r|\n/', rtrim(mb_strcut($text, 0, 1_000_000)), 20_000) ?: [];

        return '<div style="white-space:pre-wrap">'.self::html(self::lines($lines), $words).'</div>';
    }

    /** @param list<string> $lines */
    private static function lines(array $lines, int $depth = 0): string
    {
        $out = [];
        /** @var list<string> $quote */
        $quote = [];
        $flush = function () use (&$quote, &$out, $depth) {
            if ([] !== $quote) {
                $out[] = '<blockquote>'.self::lines(array_map(static fn ($l) => (string) preg_replace('/^>\s?/', '', $l), $quote), $depth + 1).'</blockquote>';
                $quote = [];
            }
        };
        foreach ($lines as $l) {
            if ($depth < self::MAX_DEPTH && str_starts_with($l, '>')) {
                $quote[] = $l;
                continue;
            }
            $flush();
            $out[] = self::links($l);
        }
        $flush();
        // Line breaks as <br>, but not around quotes (that would double the spacing)
        $html = '';
        foreach ($out as $i => $part) {
            $block = str_starts_with($part, '<blockquote>');
            $prevBlock = $i > 0 && str_starts_with($out[$i - 1], '<blockquote>');
            $html .= ($i > 0 && !$block && !$prevBlock ? '<br>' : '').$part;
        }

        return $html;
    }

    private static function links(string $line): string
    {
        $out = '';
        foreach (preg_split('~(\bhttps?://[^\s<>"]+)~i', $line, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [$line] as $i => $part) {
            if (0 === $i % 2) {
                $out .= htmlspecialchars($part);
                continue;
            }
            $url = rtrim($part, '.,;:!?\'*');
            if (str_ends_with($url, ')') && !str_contains($url, '(')) {
                $url = rtrim($url, ').,');
            }
            $out .= '<a href="'.htmlspecialchars($url).'" target="_blank" rel="noopener noreferrer">'.htmlspecialchars($url).'</a>'.htmlspecialchars(substr($part, \strlen($url)));
        }

        return $out;
    }

    /**
     * Detaches the history from the document and returns it as cards (oldest last).
     *
     * @param array{one: string, many: string, less: string, signature: string} $words
     *
     * @return list<Element>
     */
    private static function history(Element $root, array $words, int $depth = 0): array
    {
        $start = $depth < self::MAX_DEPTH ? self::start($root) : null;
        if (null === $start) {
            return [];
        }
        [$head, $content] = $start;
        $card = self::card(self::doc($root), $head, $content);
        $nested = self::history($card['body'], $words, $depth + 1);
        self::signature($card['body'], $words['signature']);

        return [$card['el'], ...$nested];
    }

    /**
     * Header line (who, when) and content of the earlier message; both are removed from the document.
     *
     * @return array{0: string, 1: list<Node>}|null
     */
    private static function start(Element $root): ?array
    {
        // Outlook: header block "From: … Sent: …", followed by the earlier message without indentation
        $out = $root->querySelector('#divRplyFwdMsg') ?? self::outlookLine($root);
        if (null !== $out) {
            $from = $out;
            $prev = self::prevMeaningful($from);
            if ($prev instanceof Element && 'HR' === $prev->tagName) {
                $from = $prev;
            }
            $head = self::outlookHead(self::lines2($out));
            $nodes = [];
            for ($n = $out->nextSibling; null !== $n; $n = $n->nextSibling) {
                $nodes[] = $n;
            }
            foreach ($nodes as $n) {
                self::drop($n);
            }
            if ($from !== $out) {
                $from->remove();
            }
            $out->remove();

            return [$head, $nodes];
        }

        foreach ($root->querySelectorAll('blockquote') as $q) {
            $box = $q->parentElement?->closest('.gmail_quote_container, div.gmail_quote, .yahoo_quoted') ?? $q;
            if (!$root->contains($box) || $box === $root) {
                $box = $q;
            }
            $attr = $box->querySelector('.gmail_attr');
            $headNode = null;
            if (null !== $attr && $attr !== $q) {
                $headNode = $attr;
            } else {
                $p = self::prevMeaningful($box);
                if (null !== $p && preg_match(self::ATTRIBUTION, self::flat($p)) && mb_strlen(self::flat($p)) < 300) {
                    $headNode = $p;
                }
            }
            // A lot of text after the quote means a reply between the lines: leave everything as it is
            if (mb_strlen(self::trailing($box, $root)) > self::MAX_TRAIL || (null === $headNode && '' === trim(self::flat($q)))) {
                return null;
            }
            $head = null !== $headNode ? self::flat($headNode) : '';
            $nodes = [];
            foreach (iterator_to_array($q->childNodes) as $n) {
                $nodes[] = $n;
                self::drop($n);
            }
            if (null !== $headNode) {
                self::drop($headNode);
            }
            // Blank lines before and after the quote now meet: keep only one side
            $before = $box->previousSibling;
            while (null !== $box->nextSibling && self::blank($box->nextSibling) && (null === $before || self::blank($before) || ($before instanceof Element && \in_array($before->tagName, ['DIV', 'P', 'TABLE', 'UL', 'OL'], true)))) {
                self::drop($box->nextSibling);
            }
            $box->remove();

            return [$head, $nodes];
        }

        return null;
    }

    private static function outlookLine(Element $root): ?Element
    {
        foreach ($root->querySelectorAll('div, p') as $el) {
            // Look inside first: with nested boxes, each would otherwise read the text of all the others
            if (null === $el->querySelector('div, p') && preg_match(self::OUTLOOK, (string) $el->textContent)) {
                return $el;
            }
        }

        return null;
    }

    private static function outlookHead(string $t): string
    {
        $from = preg_match('/^\s*(?:Von|From)\s*:\s*(.+)$/mu', $t, $m) ? trim($m[1]) : '';
        $date = preg_match('/^\s*(?:Gesendet|Sent|Datum|Date)\s*:\s*(.+)$/mu', $t, $d) ? trim($d[1]) : '';

        return '' !== $from ? $from."\x1F".$date : '';
    }

    private static function lines2(Node $n): string
    {
        $t = '';
        foreach ($n->childNodes as $c) {
            if ($c instanceof Text) {
                $t .= str_replace("\u{A0}", ' ', $c->data);
            } elseif ($c instanceof Element) {
                $block = \in_array($c->tagName, ['BR', 'DIV', 'P'], true);
                $t .= ('BR' === $c->tagName ? '' : self::lines2($c)).($block ? "\n" : '');
            }
        }

        return $t;
    }

    /**
     * @param list<Node> $content
     *
     * @return array{el: Element, body: Element}
     */
    private static function card(Document $doc, string $head, array $content): array
    {
        [$name, $date] = self::who($head);
        $card = self::el($doc, 'div', 'ws-card');
        if ('' !== $name || '' !== $date) {
            $h = self::el($doc, 'div', 'ws-head');
            $h->append(self::el($doc, 'span', 'ws-av', mb_strtoupper(mb_substr(ltrim($name, '"\'<'), 0, 1)) ?: '·'), self::el($doc, 'b', null, $name), self::el($doc, 'span', 'ws-date', $date));
            $card->append($h);
        }
        $body = self::el($doc, 'div', 'ws-body');
        $body->append(...$content);
        self::trim($body);
        $card->append($body);

        return ['el' => $card, 'body' => $body];
    }

    /**
     * Header line → [name, date].
     *
     * @return array{0: string, 1: string}
     */
    private static function who(string $head): array
    {
        if (str_contains($head, "\x1F")) {
            [$who, $date] = explode("\x1F", $head, 2);

            return [self::name($who), trim($date)];
        }
        $h = trim((string) preg_replace('/\s+/u', ' ', $head));
        $h = rtrim($h, ': ');
        $patterns = [
            '/^(?:On|Le|El|Il|Op)\s+(?<date>.+?\d{1,2}[:.]\d{2}(?:\s*[AP]M)?)\s*,?\s+(?<who>.+?)\s+(?:wrote|a écrit|escribió|scrisse|schreef)$/iu',
            '/^Am\s+(?<date>.+?)\s+schrieb\s+(?<who>.+)$/iu',
            '/^(?<who>.+?)\s+(?:schrieb|wrote|a écrit)\s+(?:am|on|le)\s+(?<date>.+)$/iu',
            '/^(?<who>.+?)\s+(?:schrieb|wrote|a écrit)$/iu',
        ];
        foreach ($patterns as $p) {
            if (preg_match($p, $h, $m)) {
                $date = $m['date'] ?? '';

                return [self::name($m['who']), trim((string) preg_replace('/\s+Uhr$/u', '', trim($date, ', ')))];
            }
        }

        return ['' === $h ? '' : $h, ''];
    }

    private static function name(string $who): string
    {
        $who = trim(str_replace(['"', '&quot;'], '', $who));
        $plain = trim((string) preg_replace('/\s*[<(\[]?\s*(mailto:)?[^\s<>()\[\]]+@[^\s<>()\[\]]+\s*[>)\]]?\s*/u', ' ', $who));
        if ('' !== $plain) {
            return $plain;
        }

        return preg_match('/[^\s<>]+@[^\s<>]+/', $who, $m) ? $m[0] : $who;
    }

    /** Automatic footers, for example from Google Workspace, have the separator "-- " only in the plain text version. The HTML version gets it too, but only if both clearly match. */
    private static function mark(Element $root, string $plain): bool
    {
        $lines = preg_split('/\R/', mb_strcut($plain, 0, 1_000_000)) ?: [];
        $at = null;
        foreach ($lines as $i => $l) {
            if ('--' === rtrim($l)) {
                $at = $i;
            }
        }
        if (null === $at) {
            return false;
        }
        $bare = static fn (string $x): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_scrub($x));
        $start = \array_slice(array_values(array_filter(array_map(static fn (string $x) => $bare((string) preg_replace('/<[^<>]*>/', '', $x)), \array_slice($lines, $at + 1, 40)), static fn (string $x) => '' !== $x)), 0, 2);
        $texts = [];
        self::texts($root, $texts);
        $all = '';
        $offsets = [];
        foreach ($texts as $t) {
            $x = $bare($t->data);
            if ('' !== $x) {
                $offsets[\strlen($all)] = $t;
                $all .= $x;
            }
        }
        $pos = [] === $start ? false : strrpos($all, implode('', $start));
        $node = false === $pos ? null : $offsets[$pos] ?? null;
        if (null === $node || mb_strlen(substr($all, (int) $pos)) > self::MAX_SIG) {
            return false;
        }
        while (null === self::prevMeaningful($node) && $node->parentElement instanceof Element && $node->parentElement !== $root) {
            $node = $node->parentElement;
        }
        $rest = '';
        for ($n = $node; null !== $n; $n = $n->nextSibling) {
            $rest .= $n->textContent;
        }
        $before = $node->previousSibling;
        while ($before instanceof Text && self::blank($before)) {
            $before = $before->previousSibling;
        }
        $block = $node instanceof Element && \in_array($node->tagName, ['DIV', 'P', 'TABLE'], true);
        if ($bare($rest) !== substr($all, (int) $pos) || (!$block && null !== $before && !($before instanceof Element && \in_array($before->tagName, ['BR', 'DIV', 'P', 'TABLE', 'UL', 'OL', 'HR'], true)))) {
            return false;
        }
        $node->parentNode?->insertBefore(self::el(self::doc($root), 'div', null, '--'), $node);

        return true;
    }

    private static function signature(Element $root, ?string $quoted = null): void
    {
        $doc = self::doc($root);
        $marker = $root->querySelector('.gmail_signature, .moz-signature, [data-smartmail="gmail_signature"]');
        $drop = null;
        if (null === $marker) {
            $walker = [];
            self::texts($root, $walker);
            foreach ($walker as $t) {
                if ('--' !== trim(str_replace("\u{A0}", ' ', $t->data))) {
                    continue;
                }
                $prev = $t->previousSibling;
                if (null !== $prev && !($prev instanceof Element && \in_array($prev->tagName, ['BR', 'DIV', 'P'], true))) {
                    continue;
                }
                $parent = $t->parentElement;
                if (null !== $parent && $parent !== $root && '' === trim(str_replace(trim($t->data), '', (string) $parent->textContent)) && \in_array($parent->tagName, ['DIV', 'P', 'SPAN'], true)) {
                    $marker = $parent;
                } else {
                    $marker = $t;
                }
                $drop = $marker;
                break;
            }
        }
        if (null === $marker || null === $marker->parentNode) {
            return;
        }
        $nodes = [];
        if ($marker instanceof Element && null === $drop) {
            $nodes[] = $marker;
        } else {
            $next = $marker->nextSibling;
            if ($next instanceof Element && 'BR' === $next->tagName) {
                $next->remove();
            }
        }
        for ($n = $marker->nextSibling; null !== $n; $n = $n->nextSibling) {
            $nodes[] = $n;
        }
        $len = 0;
        foreach ($nodes as $n) {
            $len += mb_strlen((string) $n->textContent);
        }
        if ($len > self::MAX_SIG || 0 === $len) {
            return;
        }
        $parent = $marker->parentNode;
        if (null !== $quoted) {
            $box = self::el($doc, 'details', 'ws-qsig');
            $box->append(self::el($doc, 'summary', null, $quoted));
        } else {
            $box = self::el($doc, 'div', 'ws-sig');
        }
        $anchor = $drop ?? $marker;
        $parent->insertBefore($box, $anchor);
        foreach ($nodes as $n) {
            $box->append($n);
        }
        $drop?->remove();
        for ($p = $box->previousSibling; null !== $p && self::blank($p); $p = $box->previousSibling) {
            self::drop($p);
        }
        if ($box->firstChild instanceof Element) {
            self::trim($box);
        }
    }

    /** @param list<Text> $out */
    private static function texts(Node $n, array &$out): void
    {
        foreach ($n->childNodes as $c) {
            if ($c instanceof Text) {
                $out[] = $c;
            } elseif ($c instanceof Element && !\in_array($c->tagName, ['BLOCKQUOTE', 'DETAILS'], true)) {
                self::texts($c, $out);
            }
        }
    }

    private static function trailing(Node $from, Element $root): string
    {
        $t = '';
        for ($n = $from; null !== $n && $n !== $root; $n = $n->parentNode) {
            for ($s = $n->nextSibling; null !== $s; $s = $s->nextSibling) {
                $t .= ' '.$s->textContent;
            }
        }

        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    private static function prevMeaningful(Node $n): ?Node
    {
        for ($p = $n->previousSibling; null !== $p; $p = $p->previousSibling) {
            if (!self::blank($p)) {
                return $p;
            }
        }

        return null;
    }

    private static function blank(Node $n): bool
    {
        if ($n instanceof Text) {
            return '' === trim(str_replace("\u{A0}", ' ', $n->data));
        }

        return $n instanceof Element && ('BR' === $n->tagName || (\in_array($n->tagName, ['DIV', 'P', 'SPAN'], true) && '' === trim(str_replace("\u{A0}", ' ', (string) $n->textContent)) && null === $n->querySelector('img')));
    }

    private static function trim(Element $el): void
    {
        while (null !== $el->firstChild && self::blank($el->firstChild)) {
            self::drop($el->firstChild);
        }
        while (null !== $el->lastChild && self::blank($el->lastChild)) {
            self::drop($el->lastChild);
        }
    }

    private static function flat(Node $n): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{A0}", ' ', (string) $n->textContent)));
    }

    private static function doc(Node $n): Document
    {
        return $n->ownerDocument ?? throw new \LogicException('Knoten ohne Dokument');
    }

    private static function drop(Node $n): void
    {
        $n->parentNode?->removeChild($n);
    }

    private static function el(Document $doc, string $tag, ?string $class = null, ?string $text = null): Element
    {
        $e = $doc->createElement($tag);
        if (null !== $class) {
            $e->setAttribute('class', $class);
        }
        if (null !== $text) {
            $e->textContent = $text;
        }

        return $e;
    }
}
