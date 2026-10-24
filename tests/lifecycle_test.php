<?php
// Template ID 9000 and all service/network records are synthetic test fixtures.
// Offline: extracts the actual production functions; all I/O is mocked, no cURL/WHMCS/bootstrap.
namespace WHMCS\Database {
    class Capsule {
        public static $tables = [];
        public static function table($name) { return new \FakeQuery($name); }
        public static function schema() { return new class { function hasTable($name) { return true; } }; }
        public static function connection() { return new \FakeConnection(); }
    }
}
namespace {
use WHMCS\Database\Capsule;
class FakeQuery {
    private $name; private $filters = [];
    function __construct($name) { $this->name=$name; }
    function where($key,$op,$value=null) { if (func_num_args()===2) { $value=$op;$op='='; } $this->filters[]=fn($r)=>$op==='!='?($r[$key]??null)!=$value:($r[$key]??null)==$value; return $this; }
    function whereNotNull($key) { $this->filters[]=fn($r)=>isset($r[$key]);return $this; }
    function whereNotIn($key,$values) { $this->filters[]=fn($r)=>!in_array($r[$key]??null,$values);return $this; }
    private function matches($r) { foreach($this->filters as $f) { if (!$f($r)) return false; } return true; }
    function join(...$args) { return $this; }
    function select(...$args) { return $this; }
    function get() { return array_map(fn($r)=>(object)$r,array_values(array_filter(Capsule::$tables[$this->name]??[],fn($r)=>$this->matches($r)))); }
    function first() { return $this->get()[0]??null; }
    function pluck($key) { return array_map(fn($r)=>$r->$key,$this->get()); }
    function insert($r) { Capsule::$tables[$this->name][]=$r; }
    function update($fields) { $n=0; foreach(Capsule::$tables[$this->name] as &$r) { if($this->matches($r)) { $r=array_merge($r,$fields);$n++; } } return $n; }
    function delete() { Capsule::$tables[$this->name]=array_values(array_filter(Capsule::$tables[$this->name]??[],fn($r)=>!$this->matches($r))); }
    function updateOrInsert($where,$fields) { $q=new self($this->name);foreach($where as $k=>$v)$q->where($k,$v);if($q->first())$q->update($fields);else $q->insert(array_merge($where,$fields)); }
}
class FakeConnection {
    function getPdo() { return new FakePdo; }
    function statement($sql) {}
    function transaction($f) { return $f(); }
}
class FakePdo { function prepare($sql) { return new FakeStatement($sql); } }
class FakeStatement {
    private $sql; private $result;
    function __construct($sql) {$this->sql=$sql;}
    function execute($args) {
        $name=$args[0];
        if(strpos($this->sql,'GET_LOCK')!==false) {
            $this->result=empty($GLOBALS['locks'][$name])?1:0;
            if($this->result) { $GLOBALS['locks'][$name]=true; if(!empty($GLOBALS['yieldLock'])) {$GLOBALS['yieldLock']=false;\Fiber::suspend();} }
        } else {unset($GLOBALS['locks'][$name]);$this->result=1;}
    }
    function fetchColumn() { return $this->result; }
}
define('WHMCS',true);
require __DIR__.'/../lifecycle.php';
function loadFunctions($file,array $wanted) {
    $tokens=token_get_all(file_get_contents($file));
    for($i=0;$i<count($tokens);$i++) {
        if(!is_array($tokens[$i])||$tokens[$i][0]!==T_FUNCTION)continue;
        $name='';for($j=$i+1;$j<count($tokens);$j++){if(is_array($tokens[$j])&&$tokens[$j][0]===T_STRING){$name=$tokens[$j][1];break;}}
        if(!in_array($name,$wanted,true))continue;
        $code='';$depth=0;$body=false;
        for(;$i<count($tokens);$i++){
            $t=$tokens[$i];$code.=is_array($t)?$t[1]:$t;
            if($t==='{'||(is_array($t)&&in_array($t[0],[T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES],true))){$depth++;$body=true;}
            if($t==='}'&&--$depth===0&&$body)break;
        }
        eval('use WHMCS\\Database\\Capsule; ' . $code);
    }
}
loadFunctions(__DIR__.'/../proxmox_custom.php',[
 'proxmox_custom_ConfigOptions','proxmox_custom_GetOption','proxmox_custom_CreateAccount','proxmox_custom_ReinstallLocked',
 'proxmox_custom_getAvailableMAC','proxmox_custom_getAvailableMACLocked','proxmox_custom_getUsedMACs',
 'proxmox_custom_getUsedServiceIPs','proxmox_custom_reserveServiceIP','proxmox_custom_extractMACFromNetValue','proxmox_custom_extractPrimaryMAC',
 'proxmox_custom_configureVM','proxmox_custom_resizeDisk','proxmox_custom_cloneVM',
 'proxmox_custom_setOnBoot','proxmox_custom_SuspendAccountLocked','proxmox_custom_UnsuspendAccountLocked',
]);
loadFunctions(__DIR__.'/../api.php',['proxmox_custom_vmPath']);
function proxmox_custom_userExists(...$args) {return !empty($GLOBALS['aclFailure']);}
function proxmox_custom_removePermissions(...$args) {if(!empty($GLOBALS['aclFailure']))throw new \Exception('ACL failure');}
function logModuleCall(...$args) {}
function proxmox_custom_requireClientAction(...$args) {}
function proxmox_custom_assertVmOwnership(...$args) {}
function proxmox_custom_validateServiceFields(...$args) {}
function proxmox_custom_revokeConsoleSessions(...$args) {}
function proxmox_custom_apiRequest($h,$id,$secret,$method,$path,$fields=[],$timeout=30) {
    $GLOBALS['calls'][]=[$method,$path,$fields];
    if(($GLOBALS['failPath']??'')===$path)throw new \Exception('Injected API failure');
    if($path==='/access/permissions')return empty($GLOBALS['partialAudit'])?['/vms'=>['VM.Audit'=>1]]:[];
    if($path==='/cluster/resources')return array_map(fn($id)=>['type'=>'qemu','vmid'=>$id,'node'=>'node1'],array_keys($GLOBALS['vms']));
    if($path==='/nodes/node1/network')return [['iface'=>'vlan10','type'=>'bridge']];
    if($path==='/cluster/firewall/groups')return [['group'=>'vps-vlan10']];
    if(preg_match('~/qemu/(\d+)/config$~',$path,$m)) {
        if((int)$m[1]===9000)return ['template'=>1,'scsi0'=>'local:base,size=20G'];
        if($method==='GET')return $GLOBALS['vms'][(int)$m[1]];
        $GLOBALS['vms'][(int)$m[1]]=array_merge($GLOBALS['vms'][(int)$m[1]],$fields);return null;
    }
    if(str_ends_with($path,'/clone')) {
        $GLOBALS['vms'][$fields['newid']]=['scsi0'=>'local:clone,size=20G','description'=>$fields['description'],'status'=>'stopped'];
        if(!empty($GLOBALS['cloneTimeout']))throw new \Exception('Clone response timeout');
        return 'UPID:clone';
    }
    if(preg_match('~/qemu/(\d+)/resize$~',$path,$m)) {
        if(empty($GLOBALS['ignoreResize']))$GLOBALS['vms'][(int)$m[1]]['scsi0']='local:clone,size='.$fields['size'];
        return null;
    }
    throw new \Exception('Unexpected API '.$method.' '.$path);
}
function proxmox_custom_vmidExists($h,$i,$s,$vmid) {return isset($GLOBALS['vms'][$vmid]);}
function proxmox_custom_resolveVMNode(...$args) {return 'node1';}
function proxmox_custom_waitForTaskCompletion(...$args) {}
function proxmox_custom_saveVMDetails(...$args) {}
function proxmox_custom_getVMStatus($h,$i,$s,$n,$vmid) {return $GLOBALS['vms'][$vmid]['status']??'stopped';}
function proxmox_custom_stopVM(...$args) {$GLOBALS['stopped']++;}
function proxmox_custom_startVM(...$args) {$GLOBALS['started']++;}
function proxmox_custom_setNetworkSpeed(...$args) {if(!empty($GLOBALS['speedFailure']))throw new \Exception('Speed failure');}
function proxmox_custom_updateServiceDetails(...$args) {}
function proxmox_custom_configureVMIPFilter(...$args) {if(!empty($GLOBALS['ipFailure']))throw new \Exception('IP filter failure');return true;}
function proxmox_custom_configureVMFirewall(...$args) {if(!empty($GLOBALS['firewallFailure']))throw new \Exception('Firewall failure');return true;}
function proxmox_custom_configureVMIsolation(...$args) {if(!empty($GLOBALS['isolationFailure']))throw new \Exception('Isolation failure');return true;}
function proxmox_custom_getLastReinstallTime(...$args) {return 0;}
function proxmox_custom_setLastReinstallTime(...$args) {$GLOBALS['cooldown']++;}
function proxmox_custom_getVMID($id) {return $id;}
function proxmox_custom_getVMConfig($h,$i,$s,$n,$vmid) {return $GLOBALS['vms'][$vmid];}
function proxmox_custom_getPublicIP(...$args) {return '203.0.113.1';}
function proxmox_custom_TerminateAccountLocked($p) {$GLOBALS['deleted']++;unset($GLOBALS['vms'][$p['serviceid']]);return 'success';}
function resetState() {
    Capsule::$tables=['tblservers'=>[['id'=>1,'assignedips'=>"02:00:00:00:00:01=203.0.113.1;vlan10,1500,10.0.0.1\n02:00:00:00:00:02=203.0.113.2;vlan10,1500,10.0.0.2"]],
        'tblhosting'=>[['id'=>101,'dedicatedip'=>'','domainstatus'=>'Pending'],['id'=>102,'dedicatedip'=>'','domainstatus'=>'Pending']], 'mod_proxmox_provisioning'=>[]];
    foreach(['calls','vms','locks'] as $k)$GLOBALS[$k]=[];
    foreach(['started','stopped','deleted','cooldown','speedFailure','firewallFailure','ipFailure','isolationFailure','cloneTimeout','ignoreResize','yieldLock','partialAudit','aclFailure'] as $k)$GLOBALS[$k]=0;
    $GLOBALS['failPath']='';
}
function params($id=101) {return ['serviceid'=>$id,'serverid'=>1,'userid'=>7,'serverhostname'=>'host','serverusername'=>'id','serverpassword'=>'secret','password'=>'guest',
 'configoption1'=>9000,'configoption2'=>'node1','configoption3'=>2,'configoption4'=>4096,'configoption5'=>20,'configoption6'=>20,'configoption9'=>'vps-',
 'configoption10'=>'{"9000":{"cpu":2,"ramMB":3072,"diskGB":20}}','configoptions'=>[],'customfields'=>[]];}
$checks=0;
function check($condition,$name) {global $checks;if(!$condition)throw new \Exception('FAIL '.$name);$checks++;echo "PASS {$name}\n";}
function rejects($f,$name) {try{$f();}catch(\Throwable $e){check(true,$name);return;}check(false,$name);}
resetState();
foreach (['virtio','e1000','e1000e','ne2k_pci','i82559er','vmxnet3'] as $model) {
    check(proxmox_custom_extractMACFromNetValue($model.'=02:AA:00:00:00:01,bridge=vmbr0')==='02:aa:00:00:00:01','inventory recognizes '.$model.' MAC');
}
check(proxmox_custom_extractMACFromNetValue('name=eth0,hwaddr=02:AA:00:00:00:02,bridge=vmbr0')==='02:aa:00:00:00:02','LXC hwaddr parsed completely');
check(proxmox_custom_extractMACFromNetValue('virtio=02:00:00:00:00:01:99')===null,'overlong MAC rejected');
resetState();$GLOBALS['vms'][999]=['net0'=>'unsupported-format'];
rejects(fn()=>proxmox_custom_getUsedMACs('h','i','s','node1'),'unparseable inventory NIC fails closed');
resetState();
$r=proxmox_custom_validateResources(params());check($r['ramMB']===4096 && $r['rate']===2.5,'product RAM MB and Mbps normalized');
$p=params();$p['configoptions']=['RAM|Memory'=>4,'NetworkSpeed'=>3.13];$r=proxmox_custom_validateResources($p);check($r['ramMB']===4096 && $r['rate']===3.13,'existing configurable GB and MB/s preserved');
foreach([['RAM'=>2],['CPUCores'=>1],['DiskSize'=>10]] as $options){$p=params();$p['configoptions']=$options;rejects(fn()=>proxmox_custom_validateResources($p),'Windows minimum rejects '.key($options));}
$p=params();$p['configoption10']='';$p['configoptions']=['RAM'=>1,'CPUCores'=>1];check(proxmox_custom_validateResources($p)['ramMB']===1024,'empty policy remains explicitly opt-in');
resetState();$p=params();$p['configoption5']=10;$p['configoption10']='';check(str_starts_with(proxmox_custom_CreateAccount($p),'Error:'),'template real disk rejects undersized plan');check(count($GLOBALS['vms'])===0,'invalid resources never clone');
resetState();check(proxmox_custom_CreateAccount(params())==='success','valid create succeeds');check($GLOBALS['started']===1,'valid create starts once');check($GLOBALS['vms'][101]['memory']===4096,'actual configuration uses normalized memory');check(count(array_filter($GLOBALS['calls'],fn($c)=>str_ends_with($c[1],'/resize')))===0,'equal size performs no growth');
resetState();$p=params();$p['configoption5']=40;check(proxmox_custom_CreateAccount($p)==='success','larger disk provision succeeds');check($GLOBALS['vms'][101]['scsi0']==='local:clone,size=40G','disk exact target not relative growth');
resetState();$GLOBALS['ignoreResize']=1;$p=params();$p['configoption5']=40;check(str_starts_with(proxmox_custom_CreateAccount($p),'Error:'),'resize no-op detected');check($GLOBALS['started']===0,'resize failure blocks start');
foreach(['firewallFailure','isolationFailure','ipFailure','speedFailure'] as $failure){resetState();$GLOBALS[$failure]=1;check(str_starts_with(proxmox_custom_CreateAccount(params()),'Error:'),$failure.' fails create');check($GLOBALS['started']===0,$failure.' blocks start');$GLOBALS[$failure]=0;check(proxmox_custom_CreateAccount(params())==='success',$failure.' owned retry recovers');check($GLOBALS['deleted']===0,'recovery never deletes');}
resetState();$GLOBALS['cloneTimeout']=1;check(str_starts_with(proxmox_custom_CreateAccount(params()),'Error:'),'clone response timeout recorded');$GLOBALS['cloneTimeout']=0;check(proxmox_custom_CreateAccount(params())==='success','atomic description recovers clone timeout');
resetState();$GLOBALS['vms'][101]=['scsi0'=>'local:existing,size=20G'];check(str_starts_with(proxmox_custom_CreateAccount(params()),'Error:'),'never adopts arbitrary existing VM');check($GLOBALS['started']===0&&$GLOBALS['deleted']===0,'arbitrary VM untouched');
resetState();$GLOBALS['speedFailure']=1;proxmox_custom_CreateAccount(params());$GLOBALS['vms'][101]['description']='different';$GLOBALS['speedFailure']=0;check(str_starts_with(proxmox_custom_CreateAccount(params()),'Error:'),'mismatched durable ownership rejected');
resetState();$GLOBALS['failPath']='/nodes/node1/qemu/101/config';check(str_starts_with(proxmox_custom_CreateAccount(params()),'Error:'),'configure API rejection fails provisioning');check($GLOBALS['started']===0,'configure API failure blocks start');
resetState();$GLOBALS['vms'][101]=['net0'=>'virtio=02:00:00:00:00:99,bridge=vlan10','scsi0'=>'local:old,size=20G'];$result=proxmox_custom_ReinstallLocked(params());check(str_starts_with($result,'Error:'),'missing preferred MAC aborts reinstall');check($GLOBALS['deleted']===0,'reinstall preflight precedes destructive action');
resetState();$GLOBALS['vms'][101]=['net0'=>'virtio=02:00:00:00:00:01,bridge=vlan10','scsi0'=>'local:old,size=20G'];check(proxmox_custom_ReinstallLocked(params())==='success','validated reinstall preserves identity');check($GLOBALS['cooldown']>=1&&$GLOBALS['deleted']===1,'reinstall records cooldown before destructive operation');
resetState();$GLOBALS['failPath']='/cluster/resources';check(str_starts_with(proxmox_custom_CreateAccount(params()),'Error:'),'inventory failure fails closed');check($GLOBALS['vms']===[],'inventory failure cannot clone');
resetState();$GLOBALS['partialAudit']=1;check(str_starts_with(proxmox_custom_CreateAccount(params()),'Error:'),'filtered audit permission fails closed before allocation');check($GLOBALS['vms']===[],'partial inventory cannot clone');
resetState();foreach([101,102] as $service)Capsule::$tables['mod_proxmox_provisioning'][]=['service_id'=>$service,'network'=>null];
$GLOBALS['yieldLock']=true;
$f=new \Fiber(fn()=>proxmox_custom_getAvailableMAC(1,'host','id','secret','node1','','', '',101));$f->start();
rejects(fn()=>proxmox_custom_getAvailableMAC(1,'host','id','secret','node1','','','',102),'concurrent allocator waits bounded and fails busy');$f->resume();$one=$f->getReturn();$two=proxmox_custom_getAvailableMAC(1,'host','id','secret','node1','','','',102);check($one[0]!==$two[0]&&$one[1]!==$two[1],'retry selects distinct durable MAC and IP');check($GLOBALS['locks']===[],'pool lock always released');
rejects(fn()=>proxmox_custom_withLock('test',fn()=>throw new \Exception('failure')),'locked exception surfaces');check($GLOBALS['locks']===[],'exception releases lock in finally');
// Test the actual hooks' item decoder with product/option database fixtures.
loadFunctions(__DIR__.'/../hooks.php',['proxmox_custom_cartResourceParams','proxmox_custom_validateCartItem']);
resetState();
$product=params();$product['id']=1;$product['servertype']='proxmox_custom';
Capsule::$tables['tblproducts']=[$product];
Capsule::$tables['tblproductconfigoptions as o']=[['id'=>10,'optionname'=>'RAM|Memory','optiontype'=>1,'l.pid'=>1]];
Capsule::$tables['tblproductconfigoptionssub']=[['id'=>21,'configid'=>10,'optionname'=>'2|2 GB'],['id'=>22,'configid'=>10,'optionname'=>'4|4 GB']];
Capsule::$tables['tblcustomfields']=[];
check(count(proxmox_custom_validateCartItem(['pid'=>1,'configoptions'=>[10=>21]]))===1,'cart rejects Windows2GB before payment');
check(proxmox_custom_validateCartItem(['pid'=>1,'configoptions'=>[10=>22]])===[],'cart accepts Windows4GB configurable option');
check(count(proxmox_custom_validateCartItem(['pid'=>1,'configoptions'=>[10=>999]]))===1,'cart rejects option ID from outside product');
check(count(proxmox_custom_validateCartItem(['pid'=>1]))===1,'cart missing resources fails closed');
check(proxmox_custom_validateCartItem(['pid'=>999])===[],'unrelated cart products unaffected');
resetState();Capsule::$tables['mod_proxmox_provisioning'][]=['service_id'=>101,'stage'=>'configuring'];
check(str_starts_with(proxmox_custom_serviceAction(params(),'Start'),'Error: Provisioning is incomplete'),'manual start cannot bypass failed provisioning');
// Start-at-boot follows the WHMCS status: on for active services, off while suspended.
foreach(['firewallFailure','isolationFailure','ipFailure','speedFailure'] as $failure){resetState();$GLOBALS[$failure]=1;proxmox_custom_CreateAccount(params());
 check(($GLOBALS['vms'][101]['onboot']??0)!==1,$failure.' leaves an unprotected clone without start at boot');}
resetState();$GLOBALS['vms'][101]=['status'=>'running','onboot'=>1];$GLOBALS['aclFailure']=1;
check(str_starts_with(proxmox_custom_SuspendAccountLocked(params()),'Error:')&&$GLOBALS['vms'][101]['onboot']===1,'failed suspend keeps start at boot of the still active service');$GLOBALS['aclFailure']=0;
resetState();check(proxmox_custom_CreateAccount(params())==='success'&&$GLOBALS['vms'][101]['onboot']===1,'create sets start at boot');
resetState();$GLOBALS['vms'][101]=['net0'=>'virtio=02:00:00:00:00:01,bridge=vlan10','scsi0'=>'local:old,size=20G','onboot'=>0];
check(proxmox_custom_ReinstallLocked(params())==='success'&&$GLOBALS['vms'][101]['onboot']===1,'reinstall sets start at boot');
resetState();$GLOBALS['vms'][101]=['status'=>'running','onboot'=>1];
check(proxmox_custom_SuspendAccountLocked(params())==='success'&&$GLOBALS['stopped']===1&&$GLOBALS['vms'][101]['onboot']===0,'suspend stops and clears start at boot');
resetState();$GLOBALS['vms'][101]=['status'=>'stopped','onboot'=>1];
check(proxmox_custom_SuspendAccountLocked(params())==='success'&&$GLOBALS['stopped']===0&&$GLOBALS['vms'][101]['onboot']===0,'suspend of a stopped VM still clears start at boot');
resetState();$GLOBALS['vms'][101]=['status'=>'stopped','onboot'=>0];
check(proxmox_custom_UnsuspendAccountLocked(params())==='success'&&$GLOBALS['started']===1&&$GLOBALS['vms'][101]['onboot']===1,'unsuspend starts and sets start at boot');
resetState();$GLOBALS['vms'][101]=['status'=>'running','onboot'=>0];
check(proxmox_custom_UnsuspendAccountLocked(params())==='success'&&$GLOBALS['started']===0&&$GLOBALS['vms'][101]['onboot']===1,'unsuspend retry on a running VM only sets start at boot');
resetState();$GLOBALS['vms'][101]=['status'=>'running','onboot'=>1];$GLOBALS['failPath']='/nodes/node1/qemu/101/config';
check(str_starts_with(proxmox_custom_SuspendAccountLocked(params()),'Error:'),'suspend reports a start-at-boot failure for retry');
echo "{$checks} checks passed\n";
}
