<?php
declare(strict_types=1);
if (!defined('COOKIE_NAME')) { http_response_code(404); exit; }

// Only used by the authenticated office. No customer endpoint accepts a path.
const DBX_ROOT_HASH = 'bb5ab6065a917db758d8864f50ad7f5217eed76efb2858b883caac31de34a639';
const DBX_CALLBACK = 'https://alohins-webz.no/admin/';
const DBX_SCOPE = 'files.metadata.read files.content.write';

// The project name is one path component, never a path supplied by a browser.
function folderName(string $project): ?string {
    if ($project === '' || strlen($project)>255 ||
        preg_match('~[\\\\/<>:"|?*\x00-\x1f\x7f\p{Cf}]|^\s|[.\s]$|^\.|^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)|^desktop\.ini$~iuD',$project) !== 0) {
        return null;
    }
    return $project;
}

// Separate file beside the private office database. Never return credentials in list or logs.
function dbxStore(): PDO {
    global $db;
    static $store;
    if ($store) return $store;
    $dir=dirname($db->query('PRAGMA database_list')->fetch()['file']);
    $file=$dir.'/project-folders.sqlite';
    if (basename($dir)!=='.awoffice' || is_link($file)) throw new RuntimeException();
    $s=new PDO("sqlite:$file",null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $s->exec("PRAGMA busy_timeout=3000;
      CREATE TABLE IF NOT EXISTS config(id INTEGER PRIMARY KEY CHECK(id=1), app TEXT NOT NULL, root TEXT NOT NULL, refresh TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS pending(sid TEXT PRIMARY KEY, app TEXT NOT NULL, root TEXT NOT NULL, state TEXT NOT NULL, verifier TEXT NOT NULL, expires INTEGER NOT NULL);
      CREATE TABLE IF NOT EXISTS folders(offer INTEGER PRIMARY KEY, project TEXT NOT NULL, status TEXT NOT NULL, folder TEXT, updated INTEGER NOT NULL);");
    return $store=$s;
}
function dbxQuery($sql,...$values) {
    $q=dbxStore()->prepare($sql);
    $q->execute($values);
    return $q;
}
function dbxRequest(string $endpoint,array $data,string $token=''): array {
    $oauth=$endpoint==='oauth2/token';
    if (!in_array($endpoint,['oauth2/token','2/files/get_metadata','2/files/create_folder_v2'],true) ||
        (!$oauth && ($token==='' || preg_match('/[\r\n]/',$token)))) throw new RuntimeException();
    $ch=curl_init('https://api.dropboxapi.com/'.$endpoint);
    curl_setopt_array($ch,[
        CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>6, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_HTTPHEADER=>$oauth?['Content-Type: application/x-www-form-urlencoded']:
            ['Authorization: Bearer '.$token,'Content-Type: application/json'],
        CURLOPT_POSTFIELDS=>$oauth?http_build_query($data):json_encode($data,JSON_THROW_ON_ERROR)
    ]);
    $raw=curl_exec($ch);
    $http=curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($raw)) throw new RuntimeException();
    $body=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($body)) throw new RuntimeException();
    if ($http===200) return $body;
    if ($http===409 && $endpoint==='2/files/get_metadata' &&
        ($body['error']['.tag']??'')==='path' && ($body['error']['path']['.tag']??'')==='not_found') return ['.tag'=>'absent'];
    if ($http===409 && $endpoint==='2/files/create_folder_v2' &&
        ($body['error']['path']['.tag']??'')==='conflict') return ['.tag'=>'conflict'];
    throw new RuntimeException();
}
function dbxRoot(string $token,string $root): void {
    $r=dbxRequest('2/files/get_metadata',['path'=>$root],$token);
    if (($r['.tag']??'')!=='folder' || hash('sha256',$r['id']??'')!==DBX_ROOT_HASH ||
        ($r['path_display']??'')!==$root || ($r['sharing_info']['read_only']??false)) throw new RuntimeException();
}
function dbxConnect(string $action,array $input,string $sid): void {
    if ($action==='dropboxOff') {
        dbxStore()->exec('BEGIN IMMEDIATE; DELETE FROM pending; DELETE FROM config; COMMIT');
        respond();
    }
    if (!function_exists('curl_init')) reject(503);
    if ($action==='dropboxStart') {
        $app=field($input,'app',64);
        $root=rtrim(field($input,'root',400),'/');
        if (!preg_match('~^/[^/]+(?:/[^/]+)*$~uD',$root) || preg_match('~/(?:\.|\.\.)(?:/|$)~',$root)) reject(422);
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/D',$app)) reject(422);
        $verifier=bin2hex(random_bytes(32));
        $state=bin2hex(random_bytes(24));
        dbxQuery('DELETE FROM pending WHERE expires<=?',time());
        dbxQuery('REPLACE INTO pending VALUES(?,?,?,?,?,?)',$sid,$app,$root,hash('sha256',$state),$verifier,time()+600);
        $url='https://www.dropbox.com/oauth2/authorize?'.http_build_query([
            'response_type'=>'code','token_access_type'=>'offline','client_id'=>$app,'scope'=>DBX_SCOPE,
            'redirect_uri'=>DBX_CALLBACK,'state'=>$state,'code_challenge_method'=>'S256',
            'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=')
        ],'','&',PHP_QUERY_RFC3986);
        respond(['url'=>$url]);
    }
    $state=field($input,'state',64);
    $code=field($input,'code',2048);
    $pending=dbxQuery('SELECT * FROM pending WHERE sid=? AND expires>?',$sid,time())->fetch();
    if (!$pending || !hash_equals($pending['state'],hash('sha256',$state)) ||
        dbxQuery('DELETE FROM pending WHERE sid=? AND state=?',$sid,$pending['state'])->rowCount()!==1) reject(409);
    $tokens=dbxRequest('oauth2/token',['grant_type'=>'authorization_code','client_id'=>$pending['app'],
        'code'=>$code,'code_verifier'=>$pending['verifier'],'redirect_uri'=>DBX_CALLBACK]);
    if (empty($tokens['refresh_token']) || empty($tokens['access_token']) ||
        array_diff(explode(' ',DBX_SCOPE),explode(' ',$tokens['scope']??''))) reject(422);
    dbxRoot($tokens['access_token'],$pending['root']);
    dbxQuery('REPLACE INTO config VALUES(1,?,?,?)',$pending['app'],$pending['root'],$tokens['refresh_token']);
    respond();
}

function dbxStatus(array &$rows): array {
    try {
        $info=dbxQuery('SELECT root FROM config WHERE id=1')->fetch();
        $saved=dbxQuery('SELECT offer,project,status,folder FROM folders')->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $item=$saved[$r['id']]??null;
            if (!$item || $item['project']!==$r['terms']['project']) continue;
            $r['folderState']=$item['status'];
            if ($info && $item['folder']) $r['folderPath']=$info['root'].'/'.$item['project'];
        }
        return ['connected'=>(bool)$info];
    } catch (Throwable $e) { return ['unavailable'=>true]; }
}
// Only the stored, committed draft determines the path. Never rename, overwrite or share.
function dbxEnsure(string $name,string $token,string $root): array {
    dbxRoot($token,$root);
    $path=$root.'/'.$name;
    $item=dbxRequest('2/files/get_metadata',['path'=>$path],$token);
    $status='existing';
    if (($item['.tag']??'')==='absent') {
        $reply=dbxRequest('2/files/create_folder_v2',['path'=>$path,'autorename'=>false],$token);
        if (($reply['.tag']??'')==='conflict') {
            // Another save may have created the same path in the meantime.
            $item=dbxRequest('2/files/get_metadata',['path'=>$path],$token);
        } else {
            $item=$reply['metadata']??[];
            $status='created';
        }
    }
    // create_folder_v2 returns FolderMetadata directly, sometimes without .tag.
    if (($item['.tag']??($status==='created'?'folder':''))!=='folder' ||
        empty($item['id']) || mb_strtolower($item['path_display']??'','UTF-8')!==mb_strtolower($path,'UTF-8'))
        return ['conflict',null];
    return [$status,$item['id']];
}
function dbxSync(int $id): string {
    $r=query('SELECT terms,state FROM offers WHERE id=?',$id)->fetch();
    if (!$r || $r['state']==='archived') return 'skipped';
    $project=json_decode($r['terms'],true,32,JSON_THROW_ON_ERROR)['project'];
    $config=dbxQuery('SELECT * FROM config WHERE id=1')->fetch();
    if (!$config) return 'offline';
    $old=dbxQuery('SELECT * FROM folders WHERE offer=?',$id)->fetch();
    if ($old && $old['project']===$project && $old['folder']) return $old['status'];
    $name=folderName($project);
    $folder=null;
    $status='invalid';
    if ($name!==null) {
        try {
            $access=dbxRequest('oauth2/token',['client_id'=>$config['app'],'grant_type'=>'refresh_token','refresh_token'=>$config['refresh']]);
            if (empty($access['access_token'])) throw new RuntimeException();
            [$status,$folder]=dbxEnsure($name,$access['access_token'],$config['root']);
        } catch (Throwable $e) { $status='retry'; }
    }
    dbxQuery('INSERT INTO folders VALUES(?,?,?,?,?) ON CONFLICT(offer) DO UPDATE SET status=excluded.status,
        folder=excluded.folder, updated=excluded.updated, project=excluded.project
        WHERE folders.folder IS NULL OR folders.project<>excluded.project',$id,$project,$status,$folder,time());
    return $status;
}
