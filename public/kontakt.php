<?php
// Tar imot kontaktskjemaet og sender det som e-post. Lagrer ikke meldingene.
declare(strict_types=1);
namespace Kontakt;

const MOTTAKER = 'post@alohins-webz.no';
const VERT = 'alohins-webz.no';
const MAKS_PER_TIME = 30;

function svar(int $kode, bool $ok, string $tekst): void
{
    http_response_code($kode);
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    if (strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'message' => $tekst], JSON_UNESCAPED_UNICODE);
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="nb"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        . '<title>Kontakt | Alohins Webz</title><p>' . htmlspecialchars($tekst, ENT_QUOTES, 'UTF-8')
        . '</p><p><a href="/">Til forsiden</a></p></html>';
}

function felt(string $navn, int $maks, bool $flereLinjer = false): string
{
    $verdi = $_POST[$navn] ?? '';
    if (!is_string($verdi) || preg_match('//u', $verdi) !== 1) {
        return '';
    }
    // Linjeskift i enkeltfelt kunne ellers brukes til å smugle inn e-posthoder.
    $verdi = $flereLinjer
        ? preg_replace('/[^\P{C}\n\t]/u', '', str_replace(["\r\n", "\r"], "\n", $verdi))
        : preg_replace('/\p{C}+/u', ' ', $verdi);
    $verdi = trim((string) $verdi);
    return preg_match('/^.{0,' . $maks . '}/us', $verdi, $m) === 1 ? $m[0] : '';
}

// Felles grense for alle besøkende, slik at IP-adresser ikke trenger å lagres.
function innenforGrense(): bool
{
    $fil = @fopen(sys_get_temp_dir() . '/alohins-kontakt-' . md5(__DIR__), 'c+');
    if ($fil === false) {
        return true;
    }
    flock($fil, LOCK_EX);
    [$time, $antall] = array_map('intval', explode(':', (string) stream_get_contents($fil) . ':0:0'));
    $na = intdiv(time(), 3600);
    $antall = $time === $na ? $antall + 1 : 1;
    ftruncate($fil, 0);
    rewind($fil);
    fwrite($fil, $na . ':' . $antall);
    fclose($fil);
    return $antall <= MAKS_PER_TIME;
}

function behandle(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        svar(405, false, 'Bruk kontaktskjemaet på forsiden.');
        return;
    }

    $opphav = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($opphav !== '' && !in_array(parse_url($opphav, PHP_URL_HOST), [VERT, 'www.' . VERT], true)) {
        svar(403, false, 'Skjemaet kan bare sendes fra ' . VERT . '.');
        return;
    }

    // Skjult felt: bare roboter fyller det ut.
    if (felt('_gotcha', 100) !== '') {
        svar(200, true, 'Takk! Meldingen er sendt.');
        return;
    }

    $navn = felt('name', 100);
    $epost = felt('email', 200);
    $melding = felt('message', 5000, true);
    if ($navn === '' || $melding === '' || filter_var($epost, FILTER_VALIDATE_EMAIL) === false) {
        svar(422, false, 'Fyll ut navn, gyldig e-postadresse og melding.');
        return;
    }

    if (!innenforGrense()) {
        svar(429, false, 'Skjemaet er midlertidig stengt. Send en e-post til ' . MOTTAKER . '.');
        return;
    }

    $tekst = "Navn: $navn\nE-post: $epost\n"
        . 'Telefon: ' . (felt('phone', 40) ?: '-') . "\n"
        . 'Bedrift: ' . (felt('company', 150) ?: '-') . "\n\n$melding\n";
    $hoder = [
        'From' => 'Alohins Webz <' . MOTTAKER . '>',
        'Reply-To' => $epost,
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => 'base64',
    ];

    $sendt = mail(
        MOTTAKER,
        'Ny henvendelse fra ' . VERT,
        chunk_split(base64_encode($tekst)),
        $hoder,
        '-f' . MOTTAKER
    );
    $sendt
        ? svar(200, true, 'Takk! Meldingen er sendt.')
        : svar(500, false, 'Noe gikk galt. Send en e-post til ' . MOTTAKER . '.');
}

behandle();
