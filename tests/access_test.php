<?php
// Run php -n tests/access_test.php. Real access.php, mocked WHMCS authentication/DB and cURL.
namespace WHMCS\Authentication {
    class CurrentUser {
        function admin() { return $GLOBALS['identity']['admin']; }
        function user() { return $GLOBALS['identity']['user']; }
        function client() { return $GLOBALS['identity']['client']; }
    }
}
namespace WHMCS\Database {
    class Capsule { static function table($name) { return new \AccessQuery($name); } }
}
namespace {
if (extension_loaded('curl')) { throw new RuntimeException('Run this offline test with php -n (cURL disabled).'); }
define('WHMCS', true); define('ADMINAREA', true);
foreach (['CURLOPT_POST','CURLOPT_RETURNTRANSFER','CURLOPT_FOLLOWLOCATION','CURLOPT_PROTOCOLS','CURLPROTO_HTTPS','CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST','CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT','CURLOPT_HTTPHEADER','CURLOPT_POSTFIELDS','CURLINFO_HTTP_CODE'] as $i=>$name) { define($name,$i+1); }
class AccessQuery {
    private $name; private $filters=[];
    function __construct($name) { $this->name=$name; }
    function where($key,$value) { $this->filters[$key]=$value; return $this; }
    function first() { foreach (($GLOBALS['tables'][$this->name] ?? []) as $row) { foreach ($this->filters as $key=>$value) { if (($row[$key] ?? null)!=$value) { continue 2; } } return (object)$row; } return null; }
}
function check_token($scope) { $GLOBALS['nativeTokenScopes'][]=$scope; if (!$GLOBALS['validNativeToken']) { throw new RuntimeException('Invalid native token'); } return true; }
function proxmox_custom_GetOption($params,$name,$default=null) { return $params['moduleOptions'][$name] ?? $default; }
function curl_init($url) { $h=(object)['url'=>$url,'options'=>[],'closed'=>false];$GLOBALS['handles'][]=$h;return $h; }
function curl_setopt_array($h,$options) { $h->options=$options;return true; }
function curl_exec($h) { return $GLOBALS['revokeBody']; }
function curl_getinfo($h,$option) { return $GLOBALS['revokeStatus']; }
function curl_close($h) { $h->closed=true; }
require __DIR__.'/../api.php';
require __DIR__.'/../access.php';
$checks=0;$failures=[];
function check($ok,$name) { global $checks,$failures;$checks++;echo ($ok?'PASS ':'FAIL ').$name."\n";if(!$ok)$failures[]=$name; }
function failure($f,$name) { try { $f(); } catch (Throwable $e) { check(true,$name);return $e; }check(false,$name);return null; }
function success($f,$name) { try { $f();check(true,$name); } catch (Throwable $e) {check(false,$name.': '.$e->getMessage());} }
function resetAccess() {
    $GLOBALS['identity']=['admin'=>null,'user'=>(object)['id'=>8],'client'=>(object)['id'=>7]];
    $GLOBALS['tables']=['tblhosting'=>[['id'=>101,'userid'=>7,'server'=>1,'domainstatus'=>'Active']], 'tblusers_clients'=>[['auth_user_id'=>8,'client_id'=>7,'owner'=>1,'permissions'=>'']]];
    $_SESSION=['proxmox_custom_csrf'=>str_repeat('a',64)];$_POST=['proxmox_token'=>str_repeat('a',64)];$_SERVER['REQUEST_METHOD']='POST';
    $GLOBALS['validNativeToken']=true;$GLOBALS['nativeTokenScopes']=[];$GLOBALS['handles']=[];$GLOBALS['revokeBody']='{"ok":true}';$GLOBALS['revokeStatus']=200;
}
function params() { return ['serviceid'=>101,'userid'=>7,'serverid'=>1,'moduleOptions'=>['EnableConsole'=>'on']]; }
resetAccess();success(fn()=>proxmox_custom_requireClientAction(params(),true),'owner may POST console with valid token');
resetAccess();$_SERVER['REQUEST_METHOD']='GET';failure(fn()=>proxmox_custom_requireClientAction(params(),true),'GET console request rejected');
foreach (['missing','wrong','array','short-session'] as $kind) { resetAccess();if($kind==='missing')unset($_POST['proxmox_token']);if($kind==='wrong')$_POST['proxmox_token']=str_repeat('b',64);if($kind==='array')$_POST['proxmox_token']=['a'];if($kind==='short-session')$_SESSION['proxmox_custom_csrf']='a';failure(fn()=>proxmox_custom_requireClientAction(params(),true),'CSRF '.$kind.' rejected'); }
resetAccess();$GLOBALS['identity']['user']=null;failure(fn()=>proxmox_custom_requireClientAction(params()),'anonymous user rejected');
resetAccess();$GLOBALS['identity']['client']=null;failure(fn()=>proxmox_custom_requireClientAction(params()),'missing active client rejected');
resetAccess();$GLOBALS['identity']['client']->id=999;failure(fn()=>proxmox_custom_requireClientAction(params()),'other account cannot use service');
resetAccess();$GLOBALS['identity']['user']->id=999;failure(fn()=>proxmox_custom_requireClientAction(params()),'user outside account membership rejected');
resetAccess();$GLOBALS['tables']['tblusers_clients']=[];failure(fn()=>proxmox_custom_requireClientAction(params()),'missing membership rejected');
resetAccess();$p=params();$p['userid']=999;failure(fn()=>proxmox_custom_requireClientAction($p),'stale or forged params userid rejected');
resetAccess();$p=params();$p['serverid']=99;failure(fn()=>proxmox_custom_requireClientAction($p),'changed server assignment rejected');
resetAccess();$p=params();$p['serviceid']=999;failure(fn()=>proxmox_custom_requireClientAction($p),'nonexistent service rejected');
foreach (['Pending','Suspended','Terminated','Cancelled'] as $status) {resetAccess();$GLOBALS['tables']['tblhosting'][0]['domainstatus']=$status;failure(fn()=>proxmox_custom_requireClientAction(params()),'inactive '.$status.' service rejected');}
resetAccess();$p=params();$p['moduleOptions']['EnableConsole']='';failure(fn()=>proxmox_custom_requireClientAction($p,true),'disabled console rejected');success(fn()=>proxmox_custom_requireClientAction($p,false),'console disabled does not disable other permitted management');
resetAccess();$GLOBALS['tables']['tblusers_clients'][0]['owner']=0;$GLOBALS['tables']['tblusers_clients'][0]['permissions']='manageproducts';
success(fn()=>proxmox_custom_requireClientAction(params(),false),'delegate with manageproducts may manage');failure(fn()=>proxmox_custom_requireClientAction(params(),true),'delegate console additionally requires productsso');
$GLOBALS['tables']['tblusers_clients'][0]['permissions']=' manageproducts, productsso ';success(fn()=>proxmox_custom_requireClientAction(params(),true),'delegate with both permissions may open console');
$GLOBALS['tables']['tblusers_clients'][0]['permissions']='productsso';failure(fn()=>proxmox_custom_requireClientAction(params(),true),'productsso alone cannot manage console');
$GLOBALS['tables']['tblusers_clients'][0]['permissions']='manageproducts-extra,productsso';failure(fn()=>proxmox_custom_requireClientAction(params(),true),'delegate permission substring not accepted');
resetAccess();$GLOBALS['identity']['admin']=(object)['id'=>1];$GLOBALS['identity']['user']=null;$GLOBALS['identity']['client']=null;
success(fn()=>proxmox_custom_requireClientAction(params(),true),'admin with valid native token may manage');check($GLOBALS['nativeTokenScopes']===['WHMCS.admin.default'],'admin invokes native WHMCS CSRF validation');
$GLOBALS['validNativeToken']=false;failure(fn()=>proxmox_custom_requireClientAction(params(),true),'admin invalid native CSRF token rejected');
$_SERVER['REQUEST_METHOD']='GET';failure(fn()=>proxmox_custom_requireClientAction(params(),true),'admin GET still rejected');
resetAccess();putenv('CONSOLE_SHARED_SECRET');failure(fn()=>proxmox_custom_consoleGrant(params(),'pve1',101),'missing shared signing secret rejected');
putenv('CONSOLE_SHARED_SECRET=short');failure(fn()=>proxmox_custom_consoleGrant(params(),'pve1',101),'short shared signing secret rejected');
$secret=str_repeat('signing-secret-',4);putenv('CONSOLE_SHARED_SECRET='.$secret);
$before=time();$grant=proxmox_custom_consoleGrant(params(),'pve1',101);[$encoded,$signature]=explode('.',$grant);$payload=json_decode(base64_decode(strtr($encoded,'-_','+/')),true);
$expected=rtrim(strtr(base64_encode(hash_hmac('sha256',$encoded,$secret,true)),'+/','-_'),'=');
check(hash_equals($expected,$signature),'console grant HMAC authenticates exact encoded payload');
check($payload['v']===1&&$payload['aud']==='whmcs-proxmox-console'&&$payload['server']==='1'&&$payload['sub']===101&&$payload['node']==='pve1'&&$payload['vmid']===101,'grant binds version audience server service and VM route');
check($payload['iat']>=$before&&$payload['exp']-$payload['iat']===60&&$payload['exp']<=time()+60,'grant validity bounded to 60 seconds');
check(strlen($payload['jti'])===48&&ctype_xdigit($payload['jti'])&&proxmox_custom_consoleGrant(params(),'pve1',101)!==$grant,'grants carry independent cryptographic nonces');
check(!str_contains($grant,$secret)&&!str_contains($encoded,'='),'grant has no signing secret or base64 padding');
failure(fn()=>proxmox_custom_consoleGrant(params(),'../node',101),'grant validates VM route before signing');
$revoke=proxmox_custom_consoleGrant(params(),'',0,true);[$encoded,$signature]=explode('.',$revoke);$payload=json_decode(base64_decode(strtr($encoded,'-_','+/')),true);
check($payload['aud']==='whmcs-proxmox-console-revoke'&&$payload['server']==='1'&&$payload['sub']===101&&!isset($payload['vmid'],$payload['node']),'revoke audience binds entire service without VM route');
check(hash_equals(rtrim(strtr(base64_encode(hash_hmac('sha256',$encoded,$secret,true)),'+/','-_'),'='),$signature),'revoke contract independently HMAC signed');
resetAccess();putenv('CONSOLE_PUBLIC_ORIGIN');proxmox_custom_revokeConsoleSessions(params());check($GLOBALS['handles']===[],'unconfigured console has no revocation request');
putenv('CONSOLE_PUBLIC_ORIGIN=https://console.example.test');proxmox_custom_revokeConsoleSessions(params());$h=$GLOBALS['handles'][0];
check($h->url==='https://console.example.test/api/revoke'&&$h->closed,'revoke targets configured HTTPS origin and closes handle');
check($h->options[CURLOPT_SSL_VERIFYPEER]===true&&$h->options[CURLOPT_SSL_VERIFYHOST]===2&&$h->options[CURLOPT_FOLLOWLOCATION]===false&&$h->options[CURLOPT_PROTOCOLS]===CURLPROTO_HTTPS,'revoke transport verifies TLS and forbids redirect/protocol changes');
$posted=json_decode($h->options[CURLOPT_POSTFIELDS],true);check(isset($posted['grant'])&&count($posted)===1,'revoke POST carries only signed service grant');
foreach ([302,401,500] as $status) {resetAccess();$GLOBALS['revokeStatus']=$status;failure(fn()=>proxmox_custom_revokeConsoleSessions(params()),'revoke HTTP '.$status.' fails closed');check($GLOBALS['handles'][0]->closed,'failed revoke closes handle');}
resetAccess();$GLOBALS['revokeBody']=false;failure(fn()=>proxmox_custom_revokeConsoleSessions(params()),'revoke transport failure fails closed');
putenv('CONSOLE_PUBLIC_ORIGIN=http://console.example.test');failure(fn()=>proxmox_custom_revokeConsoleSessions(params()),'revoke rejects cleartext origin');
putenv('CONSOLE_PUBLIC_ORIGIN');putenv('CONSOLE_SHARED_SECRET');
echo $checks.' checks, '.count($failures)." failures\n";exit($failures?1:0);
}
