<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Render\Renderer;
use Leporello\SiteFiles;
use Leporello\TestHooks;
use Leporello\Users\Access;
use Leporello\Users\Accounts;
use Leporello\Users\Sessions;
use Leporello\Users\Stage;

/**
 * "Seite bearbeiten" on every public Page that the person may change, for a browser that is logged in to the panel. It opens that
 * Page in the panel.
 *
 * The session's own cookie stays with `/panel/`. A login sets a second one for the whole Site, the
 * mark: the hash under which the server keeps the session. It opens nothing, and says only which session to
 * look for, so the button ends with it. A request with a cookie never gets a Page from the HTML cache nor
 * stores one, so no visitor's Page holds the button.
 *
 * It must not disturb the Page. It has no inline script and no inline style, which the Site's
 * Content-Security-Policy may refuse, it lies outside the Page's flow, and its shadow root keeps the
 * Site's styles out. Without its stylesheet it stays hidden.
 *
 * Its script runs only when someone presses the button. It leaves the words in the middle of the screen in this
 * browser's storage, and the panel opens the Page there (panel/src/Arrival.ts). Without it the Page opens at its top.
 */
final readonly class EditButton
{
    public const string PREFIX = '/_leporello/bearbeiten/';
    public const string COOKIE = 'leporello_edit';

    /** The name of the panel's own tab (panel/src/OneTab.ts). A browser goes back to it when the panel opened this one, and else opens it. */
    private const string TAB = 'leporello-panel';

    /** The path after PREFIX that puts the button away for the day. */
    private const string AWAY = 'weg';

    /**
     * The path after PREFIX that whoever goes to the website to change something comes by (panel/src/OneTab.ts): it takes
     * back that they put the button away, and leads to the home Page with the button as its target. There it stands large
     * and says what to do with it, until they go on to the next Page. That takes no script and nothing to remember.
     */
    private const string SHOWN = 'zeigen';
    private const string TARGET = 'leporello-bearbeiten';

    /** The Page loads it as well, where the rules that start with `:host` match nothing. */
    private const string STYLES = <<<'CSS'
        leporello-edit{position:fixed!important;left:0;bottom:0;z-index:2147483646;margin:0!important}
        :host .bar[hidden]{position:fixed;left:max(16px,env(safe-area-inset-left));bottom:max(16px,env(safe-area-inset-bottom));display:flex;align-items:stretch;border-radius:999px;background:#18191b;color:#fff;font:500 15px/20px system-ui,sans-serif;box-shadow:0 0 0 1px rgb(255 255 255/.35),0 2px 10px rgb(0 0 0/.25)}
        :host a,:host button{display:flex;align-items:center;min-height:44px;box-sizing:border-box;color:inherit;font:inherit;text-decoration:none;cursor:pointer}
        :host a{gap:8px;padding:0 6px 0 16px;border-radius:999px 0 0 999px}
        :host form{display:flex;margin:0}
        :host button{justify-content:center;width:44px;padding:0;border:0;border-radius:0 999px 999px 0;background:none}
        :host a:hover,:host button:hover{background:#3a3c40}
        :host a:focus-visible,:host button:focus-visible{outline:2px solid #fff;outline-offset:-4px}
        :host p{display:none}
        :host(:target) .bar[hidden]{flex-wrap:wrap;width:min(340px,calc(100vw - 32px));border-radius:20px;font-size:19px;line-height:26px;animation:shown .5s ease-out}
        :host(:target) p{display:block;flex:1 0 100%;box-sizing:border-box;margin:0;padding:18px 20px 14px;font-weight:400;font-size:17px}
        :host(:target) a{flex:1;min-height:60px;padding-left:20px;background:#fff;color:#18191b;border-radius:0 0 0 20px}
        :host(:target) a:hover{background:#e5e6e2}
        :host(:target) button{width:60px;border-radius:0 0 20px 0}
        @keyframes shown{from{translate:0 24px;opacity:0}}
        @media (prefers-reduced-motion:reduce){:host .bar[hidden]{animation:none!important}}
        :host svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:1.75;stroke-linecap:round;stroke-linejoin:round}
        @media print{leporello-edit,:host .bar{display:none!important}}
        CSS;

    private const string SCRIPT = <<<'JS'
        (() => {
          const link = document.currentScript.parentElement.shadowRoot?.querySelector('a')
          const note = () => {
            const middle = innerHeight * 0.4
            const seen = new Map()
            const found = []
            const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
            while (walk.nextNode()) {
              const words = walk.currentNode.data.replace(/\s+/g, ' ').trim()
              let around = walk.currentNode.parentElement
              if (words === '' || around.closest('script, style, noscript, template')) continue
              const nth = seen.get(words) ?? 0
              seen.set(words, nth + 1)
              const range = document.createRange()
              range.selectNodeContents(walk.currentNode)
              const { left, right, top, bottom } = range.getBoundingClientRect()
              if (!/[\p{L}\p{N}]{2}/u.test(words) || top < 0 || bottom > innerHeight || right - left < 3) continue
              // What lies under a menu that stays, or in it, is not what someone reads.
              const hit = document.elementFromPoint((left + right) / 2, (top + bottom) / 2)
              if (hit === null || !(around.contains(hit) || hit.contains(around))) continue
              while (around && !['fixed', 'sticky'].includes(getComputedStyle(around).position)) around = around.parentElement
              if (!around) found.push({ words, nth, top: Math.round(top) })
            }
            found.sort((a, b) => Math.abs(a.top - middle) - Math.abs(b.top - middle))
            try {
              if (scrollY < 80) localStorage.removeItem('leporello.arrival')
              else localStorage.setItem('leporello.arrival', JSON.stringify({ page: link.hash.split('/').at(-1), at: Date.now(), places: found.slice(0, 8) }))
            } catch {
              // The Page opens at its top then.
            }
          }
          link?.addEventListener('click', note)
          link?.addEventListener('auxclick', note)
        })()
        JS;

    public function __construct(private SiteFiles $site) {}

    /** The Set-Cookie value that marks this browser until the session $id ends by itself. */
    public static function mark(string $id, int $expiresAt): string
    {
        return self::cookie(Sessions::mark($id), $expiresAt - time());
    }

    /** The Set-Cookie value that takes the mark back. */
    public static function cleared(): string
    {
        return self::cookie('', 0);
    }

    /** Whether the browser that sent $cookie has the mark of the session $id. */
    public static function isMarked(string $cookie, string $id): bool
    {
        return explode('.', $cookie)[0] === Sessions::mark($id);
    }

    /**
     * The button's stylesheet or script, its own form's post, which puts it away until midnight, or the way that brings it back.
     *
     * @return array{int, string, array<string, string>}
     */
    public function answer(string $method, string $path, string $cookie, mixed $back): array
    {
        $file = substr($path, strlen(self::PREFIX));
        if ($file === self::stylesheet() && $method === 'GET') {
            return [200, self::STYLES, ['Content-Type' => 'text/css; charset=utf-8', 'Cache-Control' => 'public, max-age=31536000, immutable']];
        }
        if ($file === self::script() && $method === 'GET') {
            return [200, self::SCRIPT, ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=31536000, immutable']];
        }
        $mark = explode('.', $cookie)[0];
        $session = Sessions::of($this->site)->marked($mark);
        if ($file === self::SHOWN && $method === 'GET') {
            return [303, '', ['Location' => '/#' . self::TARGET, 'Set-Cookie' => $session === null ? self::cleared() : self::cookie($mark, $session->expiresAt - time()), 'Cache-Control' => 'no-store']];
        }
        if ($file !== self::AWAY || $method !== 'POST') {
            return [404, '', ['Cache-Control' => 'no-store']];
        }

        return [303, '', [
            // Only a path of this Site: after `//` or `/\` a browser reads a host.
            'Location' => is_string($back) && preg_match('~\A/(?![/\\\\])[^\x00-\x20\x7f\\\\]*\z~', $back) === 1 ? $back : '/',
            'Set-Cookie' => $session === null ? self::cleared() : self::cookie("$mark.{$this->site->now()->modify('tomorrow')->getTimestamp()}", $session->expiresAt - time()),
            'Cache-Control' => 'no-store',
        ]];
    }

    /**
     * $answer, Front's for $path, with the button when it is a Page and $cookie marks a login that still counts.
     *
     * @param array{int, string, array<string, string>} $answer
     * @return array{int, string, array<string, string>}
     */
    public function on(array $answer, string $method, string $path, string $cookie, Renderer $renderer): array
    {
        [$status, $body, $headers] = $answer;
        [$mark, $away] = explode('.', $cookie, 2) + [1 => '0'];
        $session = Sessions::of($this->site)->marked($mark);
        $account = $session?->stage === Stage::Full ? Accounts::of($this->site)->find($session->accountId) : null;
        if ($session === null || $account === null) {
            return [$status, $body, $headers + ['Set-Cookie' => self::cleared()]];
        }
        $page = $status === 200 && $method === 'GET' && !isset($headers['Content-Type']) && (int) $away <= TestHooks::time() ? $renderer->pageAt($path) : null;
        if ($page === null || !Access::of($this->site, $account)->mayCreate($page->template)) {
            return $answer;
        }

        return [$status, self::placed($body, $page->id, $path), ['Cache-Control' => 'private, no-store'] + $headers];
    }

    private static function placed(string $html, string $page, string $path): string
    {
        $styles = '<link rel="stylesheet" href="' . self::PREFIX . self::stylesheet() . '">';
        $back = htmlspecialchars($path, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5);
        $button = '<leporello-edit id="' . self::TARGET . "\" lang=\"de\"><template shadowrootmode=\"open\">$styles<div class=\"bar\" role=\"group\" aria-label=\"Leporello\" hidden><p>Geh auf die Seite, die du ändern willst. Dann drück hier:</p>"
            . "<a href=\"/panel/#/seiten/$page\" target=\"" . self::TAB . "\"><svg viewBox=\"0 0 24 24\" aria-hidden=\"true\"><path d=\"M4 20l1-4L16.5 4.5a2.1 2.1 0 0 1 3 3L8 19z\"/></svg>Seite bearbeiten</a>"
            . '<form method="post" action="' . self::PREFIX . self::AWAY . "\"><input type=\"hidden\" name=\"zurueck\" value=\"$back\">"
            . '<button aria-label="Für heute ausblenden" title="Für heute ausblenden"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7l10 10M17 7L7 17"/></svg></button></form>'
            . '</div></template><script src="' . self::PREFIX . self::script() . '"></script></leporello-edit>';
        // In the head too, so the browser waits for it and the empty element never takes room in the Page.
        $head = stripos($html, '</head>');
        if ($head !== false) {
            $html = substr($html, 0, $head) . $styles . substr($html, $head);
        }

        return Preview::beforeTheEnd($html, $button);
    }

    /** Its name holds the hash of its bytes, so a browser keeps it until a release changes it. */
    private static function stylesheet(): string
    {
        return substr(hash('sha256', self::STYLES), 0, 16) . '.css';
    }

    private static function script(): string
    {
        return substr(hash('sha256', self::SCRIPT), 0, 16) . '.js';
    }

    private static function cookie(string $value, int $maxAge): string
    {
        return self::COOKIE . "=$value; Path=/; Max-Age=" . max(0, $maxAge) . '; Secure; HttpOnly; SameSite=Lax';
    }
}
