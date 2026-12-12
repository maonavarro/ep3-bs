<?php

namespace Ranking\View\Helper;

use Throwable;
use Ranking\Service\RankingService;
use Zend\ServiceManager\ServiceLocatorInterface;
use Zend\View\Helper\AbstractHelper;

/**
 * In-app notice for players: challenges waiting for an answer (accept, reject or decide later)
 * and results waiting to be reported or confirmed. Also gives the count for the badge next to "Ranking".
 */
class RankingNotice extends AbstractHelper
{

    protected $serviceLocator;
    protected $loaded = false;
    protected $matches = array();
    protected $cancellations = array();
    protected $uid;

    public function __construct(ServiceLocatorInterface $serviceLocator)
    {
        $this->serviceLocator = $serviceLocator;
    }

    public function __invoke()
    {
        return $this;
    }

    /**
     * Matches that need an action of the logged in player: uid => list of (match, action).
     */
    protected function load()
    {
        if ($this->loaded) {
            return $this->matches;
        }

        $this->loaded = true;

        try {
            $user = $this->serviceLocator->get('User\Manager\UserSessionManager')->getSessionUser();

            if (! $user) {
                return $this->matches;
            }

            /** @var RankingService $ranking */
            $ranking = $this->serviceLocator->get('Ranking\Service\RankingService');

            $this->uid = $user->need('uid');
            $player = $ranking->getPlayer($this->uid);

            if (! $player) {
                return $this->matches;
            }

            foreach ($ranking->getMatchesOfPlayer($this->uid, 50) as $match) {
                $action = $ranking->getNextActionFor($match, $this->uid);

                if ($action) {
                    $this->matches[] = array('match' => $match, 'action' => $action);
                }
            }
        } catch (Throwable $e) {
            /* The notice must never break a page */
            error_log('Ranking notice failed: ' . $e->getMessage());
            $this->matches = array();
        }

        /* Separately, so a problem here never hides the challenges */
        try {
            if ($this->uid && isset($ranking)) {
                $this->cancellations = $ranking->getUnseenCancellationsFor($this->uid);
            }
        } catch (Throwable $e) {
            error_log('Ranking notice (cancellations) failed: ' . $e->getMessage());
            $this->cancellations = array();
        }

        return $this->matches;
    }

    public function count()
    {
        return count($this->load()) + count($this->cancellations);
    }

    /**
     * Small red counter for buttons and links.
     */
    public function badge()
    {
        $count = $this->count();

        if (! $count) {
            return '';
        }

        return sprintf(' <span style="display:inline-block;min-width:18px;padding:0 6px;border-radius:999px;background:#C0392B;color:#FFF;font-size:0.8em;font-weight:bold;line-height:18px;text-align:center;" title="Retos que necesitan su respuesta">%d</span>', $count);
    }

    /**
     * The notice card, shown on every page while something is pending.
     */
    public function banner()
    {
        $items = $this->load();
        $cancellations = $this->cancellations;

        $view = $this->getView();
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';

        /* Not on the challenge pages themselves, they already show the actions */
        if (preg_match('#/ranking/(reto|retos)(/|$)#', $path)) {
            $items = array();
        }

        if (preg_match('#/ranking/reto(/|$)#', $path)) {
            $cancellations = array();
        }

        if (! ($items || $cancellations)) {
            return '';
        }

        $html = '';

        if ($cancellations) {
            $html .= '<div class="rk-notice">';

            foreach (array_slice($cancellations, 0, 3) as $m) {
                $url = $view->url('ranking/challenge', array('mid' => $m['mid']));
                $by = $m['cancelled_by'] == $m['challenger_uid'] ? $m['challenger_alias'] : $m['rival_alias'];

                $html .= '<div class="rk-notice-item rk-notice-cancel">';
                $html .= '<div class="rk-notice-text"><b>' . $view->escapeHtml($by) . ' canceló el reto</b>';
                $html .= '<br><span>' . $view->escapeHtml(ucfirst($this->when($m)))
                    . ($m['bid'] ? ' &middot; la cancha quedó libre' : '') . '</span>';

                if ($m['cancel_reason']) {
                    $html .= '<br><span class="rk-notice-msg">Motivo: &laquo;' . $view->escapeHtml($m['cancel_reason']) . '&raquo;</span>';
                }

                $html .= '</div><div class="rk-notice-actions">';
                $html .= '<form method="post" action="' . $url . '"><input type="hidden" name="do" value="seen">'
                    . '<input type="hidden" name="back" value="' . $view->escapeHtmlAttr($_SERVER['REQUEST_URI'] ?? '') . '">'
                    . '<button type="submit" class="rk-notice-btn">Entendido</button></form>';
                $html .= '</div></div>';
            }

            $html .= '</div>';
        }

        if (! $items) {
            return $html . $this->assets();
        }

        $challenges = array_filter($items, function ($item) { return $item['action'] == 'answer'; });
        $others = array_filter($items, function ($item) { return $item['action'] != 'answer'; });

        /* "Decide later" lasts until the player signs in again (new session id) or gets a new challenge */
        $key = 'rk-later-' . substr(md5((string) session_id()), 0, 8) . '-' . implode('-', array_map(function ($item) { return $item['match']['mid'] . $item['match']['status']; }, $items));

        $html .= '<div class="rk-notice" id="rk-notice" data-key="' . $view->escapeHtmlAttr($key) . '">';

        if ($challenges) {
            /* Pop-up with the challenge(s), shown when the player opens the app, until answered or "decide later" */
            $html .= '<div class="rk-modal" id="rk-modal" role="dialog" aria-modal="true" aria-labelledby="rk-modal-title" hidden>';
            $html .= '<div class="rk-modal-box">';
            $html .= '<p class="rk-modal-kicker">Ranking</p>';
            $html .= '<h2 id="rk-modal-title">' . (count($challenges) == 1 ? '¡Tiene un reto!' : '¡Tiene ' . count($challenges) . ' retos!') . '</h2>';

            foreach (array_slice($challenges, 0, 3) as $item) {
                $m = $item['match'];
                $url = $view->url('ranking/challenge', array('mid' => $m['mid']));

                $html .= '<div class="rk-modal-item">';
                $html .= '<p class="rk-modal-who"><b>' . $view->escapeHtml($m['challenger_alias']) . '</b>'
                    . ($m['replaces_mid'] ? ' propone un nuevo horario para su reto' : ' le retó a un partido') . '</p>';
                $html .= '<dl class="rk-modal-data">';
                $html .= '<dt>Cuándo</dt><dd>' . $view->escapeHtml(ucfirst($this->when($m, true))) . '</dd>';

                if ($m['square_name']) {
                    $html .= '<dt>' . $view->escapeHtml($view->option('subject.square.type')) . '</dt><dd>' . $view->escapeHtml($m['square_name']) . '</dd>';
                }

                if ($m['message']) {
                    $html .= '<dt>Mensaje</dt><dd class="rk-notice-msg">&laquo;' . $view->escapeHtml($m['message']) . '&raquo;</dd>';
                }

                $html .= '</dl>';
                $html .= '<p class="rk-modal-hint">La cancha ya está apartada a nombre de ' . $view->escapeHtml($m['challenger_alias']) . '. Si rechaza o no responde a tiempo, se libera.</p>';
                $html .= '<div class="rk-notice-actions">';
                $html .= '<form method="post" action="' . $url . '"><input type="hidden" name="do" value="accept"><button type="submit" class="rk-notice-btn">Aceptar reto</button></form>';
                $html .= '<a href="' . $url . '#rechazar" class="rk-notice-btn rk-notice-btn-light">Rechazar</a>';
                $html .= '</div></div>';
            }

            if (count($challenges) > 3) {
                $html .= '<p><a href="' . $view->url('ranking/challenges') . '">Ver los otros ' . (count($challenges) - 3) . ' retos</a></p>';
            }

            $html .= '<button type="button" class="rk-notice-btn rk-notice-btn-light rk-modal-later">Decidir después</button>';
            $html .= '</div></div>';

            /* Reminder on the page while the challenge is unanswered */
            $html .= '<div class="rk-notice-item"><div class="rk-notice-text"><b>'
                . (count($challenges) == 1
                    ? $view->escapeHtml(current($challenges)['match']['challenger_alias']) . ' le retó a un partido'
                    : 'Tiene ' . count($challenges) . ' retos esperando su respuesta') . '</b>'
                . (count($challenges) == 1 ? '<br><span>' . $view->escapeHtml(ucfirst($this->when(current($challenges)['match']))) . '</span>' : '') . '</div>';
            $html .= '<div class="rk-notice-actions"><button type="button" class="rk-notice-btn rk-modal-open">Ver y responder</button></div></div>';
        }

        if ($others) {
            $confirm = count(array_filter($others, function ($item) { return $item['action'] == 'confirm'; }));
            $report = count($others) - $confirm;

            $parts = array();
            if ($confirm) { $parts[] = $confirm == 1 ? '1 resultado por confirmar' : $confirm . ' resultados por confirmar'; }
            if ($report) { $parts[] = $report == 1 ? '1 partido por registrar resultado' : $report . ' partidos por registrar resultado'; }

            $html .= '<div class="rk-notice-item"><div class="rk-notice-text"><b>Ranking:</b> tiene ' . implode(' y ', $parts) . '.</div>';
            $html .= '<div class="rk-notice-actions"><a href="' . $view->url('ranking/challenges') . '" class="rk-notice-btn">Ver mis retos</a></div></div>';
        }

        $html .= '</div>';

        return $html . $this->assets();
    }

    protected function when(array $m, $withEnd = false)
    {
        if (! $m['date']) {
            return '';
        }

        $formatter = new \IntlDateFormatter('es_CO', \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, null, null, "EEEE d 'de' MMMM");

        return $formatter->format(new \DateTime($m['date'])) . ', ' . substr($m['time_start'], 0, 5)
            . ($withEnd && $m['time_end'] ? ' a ' . substr($m['time_end'], 0, 5) : '');
    }

    protected function assets()
    {
        return <<<'HTML'
<style>
    .rk-notice { max-width: 820px; margin: 0 auto 14px; text-align: left; }
    .rk-notice-item { display: flex; flex-wrap: wrap; gap: 10px 16px; align-items: center; justify-content: space-between;
        background: var(--card, #FFF); border: 1px solid var(--brand, #1F6B4A); border-left: 5px solid var(--brand, #1F6B4A);
        border-radius: 12px; padding: 12px 14px; margin-bottom: 8px; box-shadow: var(--shadow, 0 2px 8px rgba(0,0,0,0.06)); color: var(--text, #1C2420); }
    .rk-notice-text span { color: var(--muted, #5F6B64); font-size: 0.92em; }
    .rk-notice-msg { font-style: italic; }
    .rk-notice-cancel { border-color: #C0392B; border-left-color: #C0392B; }
    .rk-notice-actions { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
    .rk-notice-actions form { margin: 0; display: inline; }
    .rk-notice-btn { display: inline-block; padding: 8px 14px; border-radius: 8px; border: 1px solid var(--brand, #1F6B4A); background: var(--brand, #1F6B4A);
        color: var(--brand-ink, #FFF) !important; text-decoration: none !important; font-size: 0.92em; cursor: pointer; font-family: inherit; line-height: 1.2; }
    .rk-notice-btn-light { background: transparent; color: var(--brand, #1F6B4A) !important; }
    [data-theme="dark"] .rk-notice-btn-light { color: var(--text, #EEE) !important; }
    .rk-modal { position: fixed; inset: 0; z-index: 10000; background: rgba(0,0,0,0.55); display: flex; align-items: center; justify-content: center; padding: 16px; }
    .rk-modal[hidden] { display: none; }
    html.rk-modal-on, html.rk-modal-on body { overflow: hidden; }
    .rk-modal-box { background: var(--card, #FFF); color: var(--text, #1C2420); border-radius: 16px; padding: 20px 20px 16px; width: 100%; max-width: 440px;
        max-height: calc(100vh - 32px); overflow-y: auto; box-shadow: 0 12px 40px rgba(0,0,0,0.3); text-align: left; border-top: 6px solid var(--brand, #1F6B4A); }
    .rk-modal-kicker { margin: 0; text-transform: uppercase; letter-spacing: 0.08em; font-size: 0.75em; color: var(--muted, #5F6B64); }
    .rk-modal-box h2 { margin: 2px 0 12px; font-size: 1.4em; }
    .rk-modal-item { border-top: 1px solid var(--line, #E3E8E5); padding-top: 12px; margin-bottom: 14px; }
    .rk-modal-who { margin: 0 0 8px; font-size: 1.05em; }
    .rk-modal-data { display: grid; grid-template-columns: auto 1fr; gap: 4px 12px; margin: 0 0 8px; }
    .rk-modal-data dt { color: var(--muted, #5F6B64); }
    .rk-modal-data dd { margin: 0; }
    .rk-modal-hint { color: var(--muted, #5F6B64); font-size: 0.88em; margin: 0 0 10px; }
    .rk-modal-later { width: 100%; }
    @media (max-width: 640px) { .rk-notice-actions { width: 100%; } .rk-notice-btn { flex: 1 1 auto; text-align: center; } }
</style>
<script>
(function () {
    var box = document.getElementById('rk-notice');
    var modal = document.getElementById('rk-modal');
    if (! (box && modal)) { return; }
    var key = box.getAttribute('data-key');
    function open() { modal.hidden = false; document.documentElement.classList.add('rk-modal-on'); var b = modal.querySelector('button, a'); if (b) { b.focus(); } }
    function later() { modal.hidden = true; document.documentElement.classList.remove('rk-modal-on'); try { localStorage.setItem(key, '1'); } catch (e) {} }
    var dismissed = false;
    try { dismissed = !! localStorage.getItem(key); } catch (e) {}
    if (! dismissed) { open(); }
    modal.querySelector('.rk-modal-later').addEventListener('click', later);
    modal.addEventListener('click', function (event) { if (event.target === modal) { later(); } });
    document.addEventListener('keydown', function (event) { if (event.key === 'Escape' && ! modal.hidden) { later(); } });
    Array.prototype.forEach.call(box.querySelectorAll('.rk-modal-open'), function (button) { button.addEventListener('click', open); });
})();
</script>
HTML;
    }

}
