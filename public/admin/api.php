<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; sandbox");
header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Europe/Oslo');
const OWNER_SHA = '807384be367562c911258098714bc7be7ac2164daf81a2be8f1fe81e8db56402';
const COOKIE_NAME = '__Host-awoffice';
const CHALLENGE = '__Host-awchallenge';
const FROM = 'post@alohins-webz.no';
function respond($data=[], $status=200) {
    http_response_code($status);
    echo json_encode(['ok'=>$status===200]+$data,JSON_THROW_ON_ERROR);
    exit;
}
function reject($code=400) { respond([], $code); }
function database(): PDO {
    umask(0077);
    $root=realpath($_SERVER['DOCUMENT_ROOT']);
    if (!$root || $root==='/' || !is_dir($root)) throw new RuntimeException();
    $parent=explode('/public_html/', $root.'/',2);
    $base=count($parent)===2 ? $parent[0] : dirname($root);
    $dir=$base.'/.awoffice';
    if (!$base || is_link($dir) || (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir))
        || realpath($dir)!==$dir || strpos($dir.'/', $root.'/')===0 || !chmod($dir,0700)) throw new RuntimeException();
    $db=new PDO("sqlite:$dir/office.sqlite",null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec("PRAGMA busy_timeout=4000; PRAGMA foreign_keys=ON;
        CREATE TABLE IF NOT EXISTS login (id INTEGER PRIMARY KEY, challenge TEXT, digest TEXT, expires INTEGER, tries INTEGER, sent INTEGER, windowStart INTEGER, count INTEGER);
        CREATE TABLE IF NOT EXISTS sessions (digest TEXT PRIMARY KEY, expires INTEGER);
        CREATE TABLE IF NOT EXISTS offers (id INTEGER PRIMARY KEY, link TEXT UNIQUE, name TEXT, email TEXT, terms TEXT, state TEXT, reply TEXT, choice INTEGER, created TEXT, previous INTEGER REFERENCES offers(id));
        CREATE TABLE IF NOT EXISTS events (id INTEGER PRIMARY KEY, offer INTEGER REFERENCES offers(id), at TEXT, event TEXT);
        CREATE TABLE IF NOT EXISTS documents (id INTEGER PRIMARY KEY, offer INTEGER REFERENCES offers(id), at TEXT, kind TEXT, pdf BLOB);");
    $db->exec("CREATE TABLE IF NOT EXISTS notice_owner(id INTEGER PRIMARY KEY CHECK(id=1),email TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS notices(offer INTEGER PRIMARY KEY REFERENCES offers(id),state TEXT NOT NULL DEFAULT 'pending',attempts INTEGER NOT NULL DEFAULT 0,due INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE IF NOT EXISTS receipts(offer INTEGER PRIMARY KEY REFERENCES offers(id),state TEXT NOT NULL DEFAULT 'pending',attempts INTEGER NOT NULL DEFAULT 0,due INTEGER NOT NULL DEFAULT 0);");
    $db->exec("CREATE TABLE IF NOT EXISTS offer_revisions (
        offer INTEGER PRIMARY KEY REFERENCES offers(id), original TEXT NOT NULL, notes TEXT NOT NULL)");
    return $db;
}
function query($sql, ...$values) {
    global $db;
    $q=$db->prepare($sql);
    $q->execute($values);
    return $q;
}
function field($a,$key,$max=100,$multiline=false) {
    $s=$a[$key]??null;
    if (!is_string($s) || trim($s)==='' || mb_strlen($s,'UTF-8')>$max ||
        preg_match('/[\x00-\x09\x0b-\x1f\x{202a}-\x{202e}\x{2066}-\x{2069}]/u',$s)!==0 ||
        (!$multiline && strpos($s,"\n")!==false)) reject(422);
    return trim($s);
}
function address($a) {
    $email=field($a,'email',180);
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) reject(422);
    return strtolower($email);
}
function terms($a) {
    $o=[];
    foreach(['project','domain','plan'] as $k) $o[$k]=field($a,$k);
    foreach(['regular','base','monthly','free'] as $k) {
        $n=$a[$k]??null;
        if (!is_int($n) || $n<($k==='free'?0:1) || $n>10000000) reject(422);
        $o[$k]=$n;
    }
    $o['until']=field($a,'until',10);
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$o['until']);
    if (!$date || $date->format('Y-m-d')!==$o['until'] || $o['free']>12 || $o['base']>$o['regular']) reject(422);
    foreach(['scope','migration'] as $k) $o[$k]=field($a,$k,2000,true);
    if (array_key_exists('settlement',$a)) {
        if ($a['settlement']!=='yearEnd') reject(422);
        $o['settlement']='yearEnd';
    }
    return json_encode($o,JSON_THROW_ON_ERROR);
}
function eventLog($id,$event) {
    query('INSERT INTO events(offer,at,event) VALUES(?,?,?)',$id,date('c'),$event);
}
function issueCode($email) {
    global $db;
    if (!hash_equals(OWNER_SHA,hash('sha256',$email))) respond();
    $db->exec('BEGIN IMMEDIATE');
    $row=query('SELECT * FROM login WHERE id=1')->fetch();
    $now=time();
    $start=$row && $row['windowStart']>$now-3600 ? (int)$row['windowStart'] : $now;
    $count=$start===$now?0:(int)$row['count'];
    if ($row && ($row['sent']>$now-60 || $count>=6)) reject(429);
    $pin=(string)random_int(10000000,99999999);
    $challenge=bin2hex(random_bytes(32));
    query('REPLACE INTO login VALUES(1,?,?,?,0,?,?,?)',hash('sha256',$challenge),password_hash($pin,PASSWORD_DEFAULT),$now+600,$now,$start,$count+1);
    $db->exec('COMMIT');
    setcookie(CHALLENGE,$challenge,['expires'=>$now+600,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    $msg="Din engangskode for alohins-webz.no/admin/ er $pin. Gyldig i 10 minutter. Ikke del koden. Ignorer denne e-posten hvis du ikke ba om koden.";
    if (!mail($email,'Alohins Webz | Innlogging',$msg,['From'=>'Alohins Webz <'.FROM.'>','Content-Type'=>'text/plain; charset=UTF-8'],'-f'.FROM)) reject(503);
    respond();
}
function cookieFor($token,$expiry) {
    setcookie(COOKIE_NAME,$token,['expires'=>$expiry,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
}
function verifyCode($input) {
    global $db;
    $code=field($input,'code',8);
    $db->exec('BEGIN IMMEDIATE');
    $row=query('SELECT * FROM login WHERE id=1')->fetch();
    if (!$row || !hash_equals($row['challenge'],hash('sha256',$_COOKIE[CHALLENGE]??'')) || $row['expires']<=time() || $row['tries']>=5) reject(401);
    if (!password_verify($code,$row['digest'])) {
        query('UPDATE login SET tries=tries+1');
        $db->exec('COMMIT');
        reject(401);
    }
    query("UPDATE login SET digest='',expires=0");
    query('DELETE FROM sessions WHERE expires<=?',time());
    $token=bin2hex(random_bytes(32));
    $expiry=time()+3600;
    query('INSERT INTO sessions VALUES(?,?)',hash('sha256',$token),$expiry);
    $db->exec('COMMIT');
    cookieFor($token,$expiry);
    respond();
}
// A single destination for every offer, never taken from a customer submission.
function ownerMailbox() {
    $address=query('SELECT email FROM notice_owner WHERE id=1')->fetchColumn();
    return $address && hash_equals(OWNER_SHA,hash('sha256',$address)) ? $address : null;
}
// The HTML alternative includes its own image, with no remote requests.
function receiptParts($plain,$html,$logo,$cid) {
    $outer='aw_alt_'.bin2hex(random_bytes(12));
    $inner='aw_rel_'.bin2hex(random_bytes(12));
    $part=static function($type,$bytes) {
        return "Content-Type: ".$type."\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($bytes));
    };
    $body="--$outer\r\n".$part('text/plain; charset=UTF-8',$plain)
        ."--$outer\r\nContent-Type: multipart/related; type=\"text/html\"; boundary=\"$inner\"\r\n\r\n"
        ."--$inner\r\n".$part('text/html; charset=UTF-8',$html)
        ."--$inner\r\nContent-ID: <$cid>\r\nContent-Disposition: inline; filename=\"alohins-webz.png\"\r\n"
        .$part('image/png',$logo)."--$inner--\r\n--$outer--\r\n";
    return ['multipart/alternative; boundary="'.$outer.'"',$body];
}
function agreementHtml($cid,$first,$project,$package,$amount,$payment,$support,$details,$next,$terms,$ownerOffer=null,$client="") {
    $escape=static function($s){return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');};
    [$first,$project,$package,$amount,$payment,$support,$details,$next,$terms]=array_map($escape,
        [$first,$project,$package,$amount,$payment,$support,$details,$next,$terms]);
    $amount=str_replace(' ','&nbsp;',$amount);
    $details=nl2br($details,false);
    $owner=$ownerOffer!==null;
    $label=$owner?'Nytt avtalesvar':'Bekreftelse';
    $title=$owner?'Nytt avtalesvar':'Vi har mottatt ditt valg';
    $intro=$owner
        ? '<strong>'.$escape($client).'</strong> har sendt inn sitt valg for <strong>'.$project.'</strong>.'
        : 'Takk for svaret! Jeg har registrert valget ditt for <strong>'.$project.'</strong>.';
    $heading=$owner?'Neste steg':'Hva skjer nå<span style="color:#f57900">?</span>';
    if ($owner) {
        $id=(int)$ownerOffer;
        $footer=<<<HTML
<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin-top:20px">
<tr><td align="center" bgcolor="#ff8a22" style="border-radius:8px;mso-padding-alt:14px 22px">
<a href="https://alohins-webz.no/admin/#avtale-$id" style="display:inline-block;padding:14px 22px;color:#05051c;font:bold 16px/21px Arial,sans-serif;text-decoration:none;border-radius:8px">Åpne avtale #$id</a>
</td></tr></table>
<p style="margin:12px 0 0;font:14px/21px Arial,sans-serif;color:#53546c">Logg inn i avtalearkivet for å se svaret.</p>
HTML;
    } else {
        $footer=<<<HTML
<p style="margin:0 0 22px">Gi meg gjerne beskjed hvis noe er feil.</p>
<p style="margin:0">Med vennlig hilsen<br><strong style="color:#0c0c34">Oleg Alohin</strong><br><a href="https://alohins-webz.no/" style="color:#904000;text-decoration:underline">Alohins Webz</a></p>
HTML;
    }
    return <<<HTML
<!doctype html>
<html lang="nb"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>$title – $project</title>
<style>
@media screen and (max-width:480px){
  .side{padding-left:20px!important;padding-right:20px!important}
  .edge{padding:0!important}
  .summary{padding:16px!important}
  .total{display:block!important;width:100%!important;text-align:left!important;padding-top:4px!important}
}
</style></head>
<body style="margin:0;padding:0;background:#f1f2f8;color:#262640">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#f1f2f8">
<tr><td class="edge" align="center" style="padding:26px 10px">
<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0"><tr><td><![endif]-->
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#ffffff" style="max-width:600px;table-layout:fixed;border-radius:14px;font-family:Arial,Helvetica,sans-serif">
<tr><td style="padding:0;font-size:0;line-height:0;border-radius:14px 14px 0 0">
<img src="cid:$cid" width="600" alt="Alohins Webz – $label" style="display:block;width:100%;max-width:600px;height:auto;border:0;border-radius:14px 14px 0 0;color:#0c0c34;font:bold 16px/24px Arial,sans-serif">
</td></tr>
<tr><td class="side" align="left" style="padding:30px 36px 32px;font:16px/24px Arial,Helvetica,sans-serif;color:#292942;overflow-wrap:anywhere;word-wrap:break-word">
<h1 style="margin:0 0 12px;font:bold 29px/35px Arial,sans-serif;letter-spacing:-0.6px;color:#0c0c34">Hei $first<span style="color:#f57900">!</span></h1>
<p style="margin:0 0 22px">$intro</p>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#f4f5fb" style="border-radius:10px;table-layout:fixed">
<tr><td class="summary" style="padding:20px 22px;font:15px/22px Arial,sans-serif;color:#41415c">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr>
<td class="total" valign="middle" style="font:bold 17px/23px Arial,sans-serif;color:#0c0c34;word-break:break-word">$package</td>
<td class="total" align="right" valign="middle" style="font:bold 21px/25px Arial,sans-serif;color:#0c0c34;white-space:nowrap">$amount</td>
</tr></table>
<p style="margin:6px 0 15px">$payment</p>
<div style="border-top:1px solid #dcdfee;padding-top:15px">
<strong style="font:bold 17px/23px Arial,sans-serif;color:#0c0c34">$support</strong>
<p style="margin:6px 0 0">$details</p></div>
</td></tr></table>
<h2 style="margin:24px 0 8px;font:bold 19px/25px Arial,sans-serif;color:#0c0c34">$heading</h2>
<p style="margin:0 0 12px">$next</p>
<p style="margin:0 0 16px">$terms</p>
$footer
</td></tr></table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr></table></body></html>
HTML;
}
function agreementMail($address,$subject,$body,$html,$cid,bool $owner) {
    if (!$address || !filter_var($address,FILTER_VALIDATE_EMAIL) ||
        preg_match('/[\r\n,;]/',$address) || preg_match('/[\r\n]/',$subject)) return false;
    $headers=['From'=>'Alohins Webz <'.FROM.'>','MIME-Version'=>'1.0',
        'Content-Type'=>'text/plain; charset=UTF-8','Content-Transfer-Encoding'=>'base64',
        'Auto-Submitted'=>'auto-generated'];
    $title=mb_encode_mimeheader($subject,'UTF-8','B',"\r\n",9);
    // Gmail may invert HTML background colors independently of images.
    // Keep the logo, header background and accent in one opaque, inline banner.
    $logo=@file_get_contents(__DIR__.'/../avtale/'.($owner?'mail-owner.png':'mail-customer.png'));
    if ($logo && $cid) {
        [$headers['Content-Type'],$message]=receiptParts($body,$html,$logo,$cid);
        unset($headers['Content-Transfer-Encoding']);
    } else {
        $message=chunk_split(base64_encode($body));
    }
    return mail($address,$title,$message,$headers,'-f'.FROM);
}
function ownerLetter($r) {
    $o=json_decode($r['terms'],true,32,JSON_THROW_ON_ERROR);
    $answer=json_decode($r['reply'],true,32,JSON_THROW_ON_ERROR);
    $id=(int)$r['id'];
    $kr=static function($n){return number_format($n,0,',',' ').' kr';};
    $yes=$answer['choice'];
    $amount=$kr($o['base']);
    $support=$yes?'Drift Start valgt':'Egen drift valgt';
    $payment='Faktureres ved lansering med 14 dagers betalingsfrist.';
    $lines=['Hei Oleg!','', $r['name'].' har sendt inn sitt valg for '.$o['project'].'.','',
        'Avtale #'.$id,'Pakke: '.$o['plan'].' – '.$amount.' ved lansering',
        'Drift Start: '.($yes?'Ja':'Nei, kunden ordner driften selv')];
    if ($yes) {
        $free=$o['free'];
        $period=$free===0?'Ingen':($free===1?'1 måned':$free.' måneder').' fra lansering';
        $price=$kr($o['monthly']).'/mnd '.($free?'fra måned '.($free+1):'fra lansering');
        $schedule=($o['settlement']??'')==='yearEnd'?'Etterskuddsvis ved årsslutt':'Månedlig';
        $lines[]='Gratisperiode: '.$period;
        $lines[]='Drift: '.$price;
        $lines[]='Betaling for drift: '.$schedule;
        $details=($free?$period.' uten kostnad.'."\r\n":'').$price.'.'."\r\n".
            'Betaling: '.mb_strtolower($schedule,'UTF-8').'.';
    } else {
        $details='Kunden ordner driften selv. Avklar webhotell før lansering.';
    }
    $next='Valget er lagret. Ingen signatur er avgitt.';
    $terms='Kontroller svaret før du klargjør avtalen for signering.';
    $lines[]='';
    $lines[]=$next.' '.$terms;
    $lines[]='https://alohins-webz.no/admin/#avtale-'.$id;
    $cid='logo-'.bin2hex(random_bytes(12)).'@alohins-webz.no';
    $html=agreementHtml($cid,'Oleg',$o['project'],'Nettsidepakke '.$o['plan'],$amount,$payment,
        $support,$details,$next,$terms,$id,$r['name']);
    return ['Nytt avtalesvar – '.$o['project'],implode("\r\n",$lines),$html,$cid,true];
}
function customerLetter($r) {
    $o=json_decode($r['terms'],true,32,JSON_THROW_ON_ERROR);
    $answer=json_decode($r['reply'],true,32,JSON_THROW_ON_ERROR);
    $first=preg_split('/\s+/u',trim($r['name']),2)[0];
    $kr=static function($n){return number_format($n,0,',',' ').' kr';};
    $package='Nettsidepakke '.$o['plan'];
    $amount=$kr($o['base']);
    $payment='Du får faktura for nettsiden ved lansering. Betalingsfristen er 14 dager.';
    if ($answer['choice']) {
        $support='Du har valgt Drift Start.';
        $free=$o['free'];
        if ($free) {
            $rate=($free===1?'Den første måneden':'De første '.$free.' månedene').
                ' etter lansering er gratis. Deretter koster driften '.$kr($o['monthly']).' per måned.';
        } else {
            $rate='Driften koster '.$kr($o['monthly']).' per måned fra lansering.';
        }
        $schedule=($o['settlement']??'')==='yearEnd'
            ? 'Du betaler etterskuddsvis ved årsslutt, kun for levert drift'.($free?' etter gratisperioden':'').'.'
            : 'Du betaler for driften hver måned'.($free?' etter gratisperioden':'').'.';
        $details=$rate."\r\n".$schedule;
    } else {
        $support='Du har valgt å ordne driften selv.';
        $details='Vi avklarer webhotell før lansering.';
    }
    $next='Du trenger ikke å gjøre noe mer nå. Når jeg har kontrollert opplysningene, får du en egen invitasjon til å signere via Posten Signering.';
    $terms='Avtalen gjelder først når vi begge har signert. Du skal ikke betale noe nå.';
    $plain=implode("\r\n",['Hei '.$first.'!', '',
        'Takk for svaret! Jeg har registrert valget ditt for '.$o['project'].'.','',
        $package.' – '.$amount.'.',$payment,'',$support,$details,'',$next,$terms,'',
        'Gi meg gjerne beskjed hvis noe er feil.','','Med vennlig hilsen','Oleg Alohin','Alohins Webz']);
    $cid='logo-'.bin2hex(random_bytes(12)).'@alohins-webz.no';
    $html=agreementHtml($cid,$first,$o['project'],$package,$amount,$payment,$support,$details,$next,$terms);
    return ['Vi har mottatt ditt valg – '.$o['project'],$plain,$html,$cid,false];
}
function replyNotice($r) {
    return agreementMail(ownerMailbox(),...ownerLetter($r));
}
function customerReceipt($r) {
    $answer=json_decode($r['reply'],true,32,JSON_THROW_ON_ERROR);
    if ($r['email']!==($answer['email']??null) || !is_bool($answer['choice']??null)) return false;
    return agreementMail($r['email'],...customerLetter($r));
}
// Simulations read only the saved terms and name. The customer address and real
// reply are never loaded, and these messages never enter the delivery queues.
function exampleOffer($id,bool $choice) {
    $row=query('SELECT id,name,terms FROM offers WHERE id=?',$id)->fetch();
    if (!$row) reject(404);
    $row['reply']=json_encode(['choice'=>$choice],JSON_THROW_ON_ERROR);
    return $row;
}
function previewLetter() {
    requireOffice();
    $role=$_GET['preview']??null;
    $choice=$_GET['drift']??null;
    $id=$_GET['id']??null;
    if (!in_array($role,['owner','customer'],true) || !in_array($choice,['yes','no'],true)
        || !is_string($id) || !preg_match('/^[1-9][0-9]{0,17}$/D',$id)) reject(422);
    $r=exampleOffer((int)$id,$choice==='yes');
    [,, $html,$cid]=$role==='owner'?ownerLetter($r):customerLetter($r);
    $image=file_get_contents(__DIR__.'/../avtale/mail-'.$role.'.png');
    if (!$image) reject(503);
    $html=str_replace('src="cid:'.$cid.'"','src="data:image/png;base64,'.base64_encode($image).'"',$html);
    // A preview is inert, including the link back to this agreement.
    $html=preg_replace('/<a href="[^"]*"/','<a aria-disabled="true"',$html);
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'; sandbox");
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: no-referrer');
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}
function sendTestLetters($input) {
    $id=$input['id']??null;
    $mode=$input['mode']??null;
    $choice=$input['choice']??null;
    if (!is_int($id) || $id<1 || !is_bool($choice) ||
        !in_array($mode,['owner','customer','both'],true) ||
        array_diff(array_keys($input),['action','id','mode','choice'])) reject(422);
    $to=ownerMailbox();
    if (!$to) reject(503);
    $r=exampleOffer($id,$choice);
    $result=[];
    foreach ($mode==='both'?['owner','customer']:[$mode] as $role) {
        try {
            $letter=$role==='owner'?ownerLetter($r):customerLetter($r);
            $letter[0]='[TEST · '.($choice?'Drift Start':'Egen drift').'] '.$letter[0];
            $result[$role]=agreementMail($to,...$letter);
        } catch (Throwable $e) { $result[$role]=false; }
    }
    respond(['sent'=>$result]);
}
function deliverNotice($id,bool $customer) {
    $table=$customer?'receipts':'notices';
    // Only one worker can claim a given reply, even during concurrent requests.
    $now=time();
    $claimed=query("UPDATE $table SET state='sending',attempts=attempts+1
        WHERE offer=? AND state='pending' AND due<=?",$id,$now);
    if (!$claimed->rowCount()) return;
    $r=query("SELECT o.id,o.terms,o.name,o.email,o.reply,n.attempts FROM offers o JOIN $table n ON n.offer=o.id WHERE o.id=?",$id)->fetch();
    try { $sent=$customer?customerReceipt($r):replyNotice($r); } catch(Throwable $e) { $sent=false; }
    $delay=[1=>60,2=>300,3=>1800,4=>3600][$r['attempts']]??0;
    $state=$sent?'sent':($delay?'pending':'failed');
    query("UPDATE $table SET state=?,due=? WHERE offer=?",$state,$sent?$now:$now+$delay,$id);
}
function processNotices($priority=null) {
    // Notification failures must never revert a successfully recorded choice.
    foreach (['notices'=>false,'receipts'=>true] as $table=>$customer) {
        try {
            if (!$customer && !ownerMailbox()) continue;
            if ($priority!==null) deliverNotice($priority,$customer);
            $id=query("SELECT offer FROM $table WHERE state='pending' AND due<=? ORDER BY due,offer LIMIT 1",time())->fetchColumn();
            if ($id) deliverNotice($id,$customer);
        } catch(Throwable $e) { error_log('Agreement notification processing incomplete'); }
    }
}
// One-time data migration. Only the exact, unanswered draft may be revised.
// Save the original together with the additions, retaining the invitation and all prices.
function migrateScope(PDO $db) {
    $q = $db->query("SELECT terms FROM offers WHERE id=1 AND state IN ('active','sent')
        AND reply IS NULL AND choice IS NULL AND link IS NOT NULL
        AND NOT EXISTS (SELECT 1 FROM documents WHERE offer=1)
        AND NOT EXISTS (SELECT 1 FROM offer_revisions WHERE offer=1)");
    $original = $q->fetchColumn();
    $q->closeCursor();
    if (!$original) return;
    $o = json_decode($original,true,32,JSON_THROW_ON_ERROR);
    if (hash('sha256',json_encode($o,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) !==
        '784f65047b84b4b38dacda66b0fce802e4cb3819267ea7174908a12c39fd5597') return;
    $notes = [
        'Skjema for sliping' => 'Et eget skjema for sliping inngår i prisen. Besøkende kan skrive type og antall kniver eller sakser i meldingen. Kunden får forespørselen på e-post og bekrefter selv levering og henting.',
        'Lyd og video' => 'Kunden kan selv legge til lydklipp og video i innlegg. Opplæringen omfatter også hvordan større videoer kan vises via lenker fra eksterne videotjenester.',
        'Sikkerhetskopi ved avslutning' => 'Før nedleggelse eller overgang til egen drift får kunden en komplett sikkerhetskopi av nettstedets filer og database med innhold, medier og design. Leverandøren viser hvordan kopien lagres lokalt. Eksterne medier følger med som lenker. Tredjepartslisenser gjelder fortsatt.'
    ];
    $o['scope'] .= "\n".$notes['Skjema for sliping'];
    $o['migration'] .= "\n\n".$notes['Lyd og video']."\n\n".$notes['Sikkerhetskopi ved avslutning'];
    $new = terms($o);
    $db->beginTransaction();
    $update=query("UPDATE offers SET terms=? WHERE id=1 AND terms=? AND state IN ('active','sent')
        AND reply IS NULL AND choice IS NULL AND link IS NOT NULL
        AND NOT EXISTS (SELECT 1 FROM documents WHERE offer=1)
        AND NOT EXISTS (SELECT 1 FROM offer_revisions WHERE offer=1)",$new,$original);
    if ($update->rowCount()===1) {
        query('INSERT INTO offer_revisions(offer,original,notes) VALUES(1,?,?)',$original,json_encode($notes,JSON_THROW_ON_ERROR));
        eventLog(1,'scopeUpdated');
    }
    $db->commit();
}
function customer($action,$input) {
    global $db;
    $link=field($input,'token',64);
    if (strlen($link)!==64) reject(404);
    if (query('SELECT 1 FROM offers WHERE id=1 AND link=?',$link)->fetchColumn()) migrateScope($db);
    if ($action==='reply') $db->exec('BEGIN IMMEDIATE');
    $r=query("SELECT * FROM offers WHERE link=? AND state IN ('active','sent','replied')",$link)->fetch();
    if (!$r) reject(404);
    $o=json_decode($r['terms'],true);
    $notes=query('SELECT notes FROM offer_revisions WHERE offer=?',$r['id'])->fetchColumn();
    if ($action==='open') {
        $data=['offer'=>$o,'answered'=>$r['state']==='replied'];
        if ($notes) $data['changes']=json_decode($notes,true);
        respond($data);
    }
    // Reject submissions from a tab opened before the revision.
    if ($notes && ($input['revision']??null)!==1) reject(412);
    if (($input['settlement']??null)!==($o['settlement']??null)) reject(412);
    $name=field($input,'name',90);
    $email=address($input);
    $choice=$input['choice']??null;
    if (!is_bool($choice) || ($input['read']??null)!==true || $o['until']<date('Y-m-d') ||
        $r['state']==='replied' || $email!==$r['email']) reject(409);
    $answer=json_encode(compact('name','email','choice'),JSON_THROW_ON_ERROR);
    query("UPDATE offers SET state='replied',reply=? WHERE id=?",$answer,$r['id']);
    eventLog($r['id'],'replied');
    query('INSERT OR IGNORE INTO notices(offer) VALUES(?)',$r['id']);
    query('INSERT OR IGNORE INTO receipts(offer) VALUES(?)',$r['id']);
    $db->exec('COMMIT');
    ignore_user_abort(true);
    processNotices($r['id']);
    respond();
}
function requireOffice() {
    $sid=hash('sha256',$_COOKIE[COOKIE_NAME]??'');
    if (!query('SELECT 1 FROM sessions WHERE digest=? AND expires>?',$sid,time())->fetchColumn()) reject(401);
    return $sid;
}
function office($action,$input) {
    global $db;
    $sid=requireOffice();
    if (in_array($action,['list','transition','settlement','upload'],true)) migrateScope($db);
    if ($action==='testMail') sendTestLetters($input);
    if ($action==='logout') {
        query('DELETE FROM sessions WHERE digest=?',$sid);
        cookieFor('',1);
        respond();
    }
    if ($action==='list') {
        processNotices();
        $db->beginTransaction();
        $rows=query('SELECT o.*,n.state AS notice,c.state AS receipt FROM offers o
            LEFT JOIN notices n ON n.offer=o.id LEFT JOIN receipts c ON c.offer=o.id ORDER BY o.id DESC')->fetchAll();
        foreach ($rows as &$r) {
            $r['terms']=json_decode($r['terms'],true);
            $r['reply']=json_decode($r['reply']??'null',true);
            $r['events']=query('SELECT at,event FROM events WHERE offer=? ORDER BY id',$r['id'])->fetchAll();
            $r['docs']=query('SELECT id,at,kind FROM documents WHERE offer=? ORDER BY id DESC',$r['id'])->fetchAll();
        }
        $db->commit();
        $mailbox=ownerMailbox();
        respond(['rows'=>$rows,'notifications'=>$mailbox!==null,'testMailbox'=>$mailbox]);
    }
    if ($action==='download') {
        $doc=query('SELECT * FROM documents WHERE id=?',(int)($input['id']??0))->fetch();
        if (!$doc) reject(404);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="avtale-'.(int)$doc['offer'].'-'.(int)$doc['id'].'.pdf"');
        echo $doc['pdf'];
        exit;
    }
    $db->exec('BEGIN IMMEDIATE');
    $id=(int)($input['id']??0);
    $r=query('SELECT * FROM offers WHERE id=?',$id)->fetch();
    if ($action==='create') {
        $t=terms($input['terms']??[]);
        $name=field($input,'name');
        $email=address($input);
        if ($id && !$r) reject(404);
        query("INSERT INTO offers(name,email,terms,state,created,previous) VALUES(?,?,?,'draft',?,?)",$name,$email,$t,date('c'),$id?:null);
        $id=(int)$db->lastInsertId();
        eventLog($id,'draft');
    } else {
        if (!$r || $r['state']!==($input['state']??'')) reject(409);
        $o=json_decode($r['terms'],true,32,JSON_THROW_ON_ERROR);
        if (in_array($action,['transition','settlement'],true) && ($input['revision']??null)!==1 &&
            query('SELECT 1 FROM offer_revisions WHERE offer=?',$id)->fetchColumn()) reject(409);
        if (in_array($action,['transition','settlement'],true) &&
            ($input['settlement']??null)!==($o['settlement']??null)) reject(409);
        if ($action==='settlement') {
            // Adjust only an unsent draft. Keep the same link and log the revision.
            $next=$input['next']??'';
            if (!in_array($r['state'],['draft','active'],true) || $r['reply']!==null ||
                $r['choice']!==null || !in_array($next,['yearEnd','monthly'],true) ||
                $next===($o['settlement']??'monthly') ||
                query('SELECT 1 FROM documents WHERE offer=?',$id)->fetchColumn()) reject(409);
            if ($next==='yearEnd') $o['settlement']=$next;
            else unset($o['settlement']);
            query('UPDATE offers SET terms=? WHERE id=?',terms($o),$id);
            eventLog($id,$next);
        } elseif ($action==='upload') {
            $file=$_FILES['pdf']??[];
            if (($file['error']??1)!==UPLOAD_ERR_OK || $file['size']>5242880 || !is_uploaded_file($file['tmp_name'])) reject(422);
            $pdf=file_get_contents($file['tmp_name']);
            if (substr($pdf,0,5)!=='%PDF-' || strpos(substr($pdf,-2048),'%%EOF')===false ||
                (new finfo(FILEINFO_MIME_TYPE))->buffer($pdf)!=='application/pdf') reject(422);
            $stmt=$db->prepare("INSERT INTO documents(offer,at,kind,pdf) VALUES(?,?,?,?)");
            $stmt->bindValue(1,$id);
            $stmt->bindValue(2,date('c'));
            $stmt->bindValue(3,$r['state']);
            $stmt->bindValue(4,$pdf,PDO::PARAM_LOB);
            $stmt->execute();
            eventLog($id,'upload');
        } elseif ($action==='transition') {
            $next=field($input,'next',12);
            $allowed=['draft'=>['active','ready','archived'],'active'=>['sent','ready','archived'],'sent'=>['ready','archived'],
                'replied'=>['ready','archived'],'ready'=>['signing','archived'],'signing'=>['signed','archived'],'signed'=>['archived'],'archived'=>[]];
            if (!in_array($next,$allowed[$r['state']],true)) reject(409);
            if (in_array($next,['active','sent','ready','signing'],true) && json_decode($r['terms'],true)['until']<date('Y-m-d')) reject(409);
            $choice=$r['choice'];
            $link=$next==='active'?bin2hex(random_bytes(32)):($next==='sent'?$r['link']:null);
            if ($next==='ready') {
                if (($input['verified']??false)!==true || !is_bool($input['choice']??null) ||
                    ($r['reply'] && $input['choice']!==json_decode($r['reply'],true)['choice'])) reject(422);
                $choice=(int)$input['choice'];
            }
            if ($next==='signed' && !query("SELECT 1 FROM documents WHERE offer=? AND kind='signing'",$id)->fetchColumn()) reject(422);
            query('UPDATE offers SET state=?,choice=?,link=? WHERE id=?',$next,$choice,$link,$id);
            eventLog($id,$next);
        } else reject();
    }
    $db->exec('COMMIT');
    respond(['id'=>$id]);
}
try {
    if (!in_array($_SERVER['HTTP_HOST']??'',['alohins-webz.no','www.alohins-webz.no'],true)) reject(403);
    if ($_SERVER['REQUEST_METHOD']==='GET' && isset($_GET['preview'])) {
        if (($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')!=='same-origin') reject(403);
        $db=database();
        previewLetter();
    }
    if ($_SERVER['REQUEST_METHOD']!=='POST' || ($_SERVER['HTTP_X_WEBZ']??'')!=='1' ||
        ($_SERVER['HTTP_ORIGIN']??'')!=='https://'.$_SERVER['HTTP_HOST']) reject(403);
    $multipart=strpos($_SERVER['CONTENT_TYPE']??'','multipart/form-data')===0;
    $input=$multipart?$_POST:json_decode(file_get_contents('php://input',false,null,0,40000),true);
    if (!is_array($input)) reject();
    $action=field($input,'action',20);
    if ($multipart!==($action==='upload')) reject(400);
    $db=database();
    if ($action==='open') processNotices();
    if ($action==='request') issueCode(address($input));
    if ($action==='verify') verifyCode($input);
    if (in_array($action,['open','reply'],true)) customer($action,$input);
    office($action,$input);
} catch (Throwable $e) {
    respond([],503);
}
