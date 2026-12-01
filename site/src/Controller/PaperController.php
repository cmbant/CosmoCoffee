<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Arxiv\ArxivRepository;
use Cosmo\Http\HttpException;
use Cosmo\Http\Request;
use Cosmo\Http\Response;

/**
 * Paper helpers: /discuss/{id} (topic or arXiv), "start discussion", BibTeX lookup, arXiv redirects.
 * Ports of arxivref.php, arxiv_start.pl, arxivjump.pl, arxivref.pl, bibtex.php.
 */
final class PaperController extends Controller
{
    /** Forum that holds paper-discussion topics. */
    public const PAPER_FORUM = 2;

    /** /discuss/{tag}: existing discussion topic, otherwise the arXiv abstract page. */
    public function discuss(Request $r, array $p): Response
    {
        $raw = (string) $p['tag'];
        if (preg_match('#^[a-z\-]+(\.[A-Z]{2})?/new$#D', $raw)) {
            return $this->redirect('https://arxiv.org/list/' . $raw, 302);
        }
        $tag = ArxivRepository::normaliseTag($raw);
        if ($tag === '') {
            $this->notFound();
        }
        $topic = $this->app->db()->value('SELECT MIN(t.id) FROM topics t JOIN papers p ON p.id = t.paper_id WHERE p.arxiv_tag = ? AND t.visible = 1', [$tag]);
        if ($topic !== null) {
            return $this->redirect('/topic/' . $topic, 302);
        }
        return $this->redirect('https://arxiv.org/abs/' . $tag, 302);
    }

    /** Start a discussion: existing topic or a new-topic form in the paper forum (legacy arxiv_start.pl). */
    public function start(Request $r, array $p): Response
    {
        $tag = ArxivRepository::normaliseTag((string) $p['tag']);
        if ($tag === '') {
            $this->notFound();
        }
        $topic = $this->app->db()->value('SELECT MIN(t.id) FROM topics t JOIN papers p ON p.id = t.paper_id WHERE p.arxiv_tag = ? AND t.visible = 1', [$tag]);
        if ($topic !== null) {
            return $this->redirect('/topic/' . $topic, 302);
        }
        $this->requireUser($r);
        return $this->redirect('/forum/' . self::PAPER_FORUM . '/new?paper=' . rawurlencode($tag), 302);
    }

    /** Legacy /arxivref.php?a=X | abs=X | file=X */
    public function arxivref(Request $r): Response
    {
        if ($r->q('file') !== '' && preg_match('#^[\w./\-]+$#', $r->q('file')) && !str_contains($r->q('file'), '..')) {
            return $this->redirect('https://arxiv.org/' . $r->q('file'), 301);
        }
        if ($r->q('abs') !== '') {
            $tag = ArxivRepository::normaliseTag($r->q('abs'));
            return $tag !== '' ? $this->redirect('https://arxiv.org/abs/' . $tag, 301) : throw HttpException::notFound();
        }
        $a = $r->q('a') ?: $r->q('r');
        if ($a === '') {
            $this->notFound();
        }
        return $this->redirect('/discuss/' . $a, 301);
    }

    /** Legacy /arxivjump.pl?r=X: arXiv id -> discuss; otherwise an author search on arXiv. */
    public function arxivjump(Request $r): Response
    {
        $ref = trim($r->q('r'));
        if ($ref === '') {
            $this->notFound();
        }
        if (preg_match('#.+/([0-9v]{3,})|new#', $ref) || preg_match('#[0-9v]{3,}\.[0-9v]{3,}#', $ref)) {
            return $this->redirect('/discuss/' . $ref, 302);
        }
        if (preg_match('#^[0-9v]{3,}$#', $ref)) {
            return $this->redirect('/discuss/astro-ph/' . $ref, 302);
        }
        return $this->redirect('https://arxiv.org/a/?searchtype=author&query=' . rawurlencode($ref), 302);
        // (arXiv's old /find/ author-search URLs no longer exist.)
    }

    /** Legacy perl scripts take the id as the raw query string: /arxiv_start.pl?1234.5678 */
    public function legacyStart(Request $r): Response
    {
        $q = (string) ($r->server['QUERY_STRING'] ?? (string) array_key_first($r->query));
        $q = urldecode($q);
        $tag = ArxivRepository::normaliseTag($q);
        if ($tag === '') {
            return $this->redirect('/forums', 301);
        }
        return $this->redirect('/discuss/start/' . $tag, 301);
    }

    public function legacyArxivrefPl(Request $r): Response
    {
        $q = urldecode((string) ($r->server['QUERY_STRING'] ?? (string) array_key_first($r->query)));
        return $q !== '' ? $this->redirect('/discuss/' . $q, 301) : throw HttpException::notFound();
    }

    /** BibTeX from INSPIRE and ADS (legacy bibtex.php). Logged-in or rate limited; result cached. */
    public function bibtex(Request $r): Response
    {
        $raw = $r->q('arxiv');
        $tag = $raw === '' ? '' : ArxivRepository::normaliseTag($raw);
        if ($raw !== '' && $tag === '') {
            return $this->render($r, 'paper/bibtex.html.twig', ['tag' => '', 'error' => 'Not a valid arXiv identifier.', 'noindex' => true], 400);
        }
        $result = null;
        if ($tag !== '') {
            if (!$this->app->session->loggedIn()) {
                $this->throttle('bibtex_anon', $this->app->ip);
            }
            $result = $this->lookup($tag);
        }
        return $this->render($r, 'paper/bibtex.html.twig', ['tag' => $tag, 'result' => $result, 'noindex' => true]);
    }

    /** @return array{inspire:string,inspire_macros:string,ads:string,ads_url:string,best:string} */
    private function lookup(string $tag): array
    {
        $cacheFile = $this->app->config['var_dir'] . '/cache/bibtex/' . str_replace('/', '_', $tag) . '.json';
        $cached = @file_get_contents($cacheFile);
        if ($cached !== false && ($d = json_decode($cached, true)) && filemtime($cacheFile) > $this->app->clock->now() - 7 * 86400) {
            return $d;
        }
        $fetch = $this->app->config['http_fetch'] ?? null; // injectable for tests
        $get = is_callable($fetch) ? $fetch : [self::class, 'httpGet'];
        $inspire = (string) $get('https://inspirehep.net/api/arxiv/' . $tag . '?format=bibtex', []);
        $ads = '';
        $adsUrl = '';
        $key = (string) ($this->app->config['ads_key'] ?? '');
        if ($key !== '') {
            $j = json_decode((string) $get('https://api.adsabs.harvard.edu/v1/search/query?fl=bibcode&q=arXiv:' . rawurlencode($tag), ['Authorization: Bearer ' . $key]), true);
            $bibcode = $j['response']['docs'][0]['bibcode'] ?? '';
            if ($bibcode !== '') {
                $adsUrl = 'https://ui.adsabs.harvard.edu/abs/' . rawurlencode($bibcode) . '/abstract';
                $e = json_decode((string) $get('https://api.adsabs.harvard.edu/v1/export/bibtex', ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
                    (string) json_encode(['bibcode' => [$bibcode]])), true);
                $ads = trim((string) ($e['export'] ?? ''));
            }
        }
        $subs = ['Mon. Not. Roy. Astron. Soc.' => '\\mnras', 'Astrophys. J.' => '\\apj', 'Astron. Astrophys.' => '\\aap', 'Phys. Rev. Lett.' => '\\prl'];
        $macros = strtr($inspire, $subs);
        $best = self::combine($inspire, $ads);
        $res = ['inspire' => trim($inspire), 'inspire_macros' => $macros !== $inspire ? trim($macros) : '', 'ads' => $ads, 'ads_url' => $adsUrl, 'best' => $best];
        if ($inspire !== '' || $ads !== '') {
            @mkdir(dirname($cacheFile), 0775, true);
            @file_put_contents($cacheFile, json_encode($res));
        }
        return $res;
    }

    /** Legacy "BEST": INSPIRE entry with journal fields from ADS when INSPIRE has no journal yet. */
    public static function combine(string $inspire, string $ads): string
    {
        if ($ads === '' || preg_match('#ArXiv#', $ads) || preg_match('#journal#', $inspire)) {
            return '';
        }
        if (!preg_match('#(@[a-zA-Z]*)(.*?author.*?=.*?title.*?=.*?,).*?(\s*eprint.*?=.*?,)#s', $inspire, $t)) {
            return '';
        }
        preg_match('#(@[a-zA-Z]*)#', $ads, $adsTag);
        preg_match_all('#([a-z]+) = (.*?)(,\n|\n)#is', $ads, $m);
        $fields = array_combine($m[1], $m[2]) ?: [];
        $bib = ($adsTag[1] ?? $t[1]) . $t[2] . "\n";
        foreach (['booktitle', 'journal', 'year', 'month', 'volume', 'pages', 'doi'] as $f) {
            if (!empty($fields[$f])) {
                $bib .= '    ' . sprintf('%-9s', $f) . ' = ' . $fields[$f] . ",\n";
            }
        }
        return $bib . trim($t[3]) . "\n}";
    }

    public static function httpGet(string $url, array $headers, ?string $post = null): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => 'CosmoCoffee (+https://cosmocoffee.info)',
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
        ]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return is_string($out) && $code === 200 ? $out : '';
    }

    /** /help-assistant (legacy help_assist.php): full-page iframe for logged-in users. */
    public function helpAssistant(Request $r): Response
    {
        if (!$this->app->session->loggedIn()) {
            return $this->render($r, 'message.html.twig', ['title' => 'Code help assistant',
                'message' => 'Log in to access the CAMB/GetDist/Cobaya code help assistant.', 'noindex' => true, 'login_link' => true]);
        }
        $resp = Response::html('<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Code Help Assistant</title><style>html,body{margin:0;padding:0;overflow:hidden}iframe{position:fixed;inset:0;width:100vw;height:100vh;border:0}</style>'
            . '</head><body><iframe src="https://help.cosmologist.info" title="Help Assistant"></iframe></body></html>');
        $resp->setHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; frame-src https://help.cosmologist.info; frame-ancestors 'self'");
        return $resp;
    }
}
