<?php
// Pure local regression: real hook callback, existing offline test harness, no WHMCS/DB/API I/O.
$repo = dirname(__DIR__);
class Lang { public static $locale='es_ES'; public static function trans($key) { return $key==='locale' ? self::$locale : $key; } }
ob_start(); require $repo.'/tests/lifecycle_test.php'; ob_end_clean();
function add_hook($name,$priority,$callback) {$GLOBALS['reviewHooks'][$name]=$callback;}
$tokens=token_get_all(file_get_contents($repo.'/hooks.php'));
for($i=0;$i<count($tokens);$i++) {
    if(!is_array($tokens[$i])||$tokens[$i][0]!==T_STRING||$tokens[$i][1]!=='add_hook')continue;
    $code='';$depth=0;$started=false;
    for($j=$i;$j<count($tokens);$j++) {
        $t=is_array($tokens[$j])?$tokens[$j][1]:$tokens[$j];$code.=$t;
        if($t==='('){$depth++;$started=true;}elseif($t===')')$depth--;
        if($started&&$depth===0&&$t===';')break;
    }
    if(preg_match('/^add_hook\(\s*\x27(?:ShoppingCartValidate(?:ProductUpdate|Checkout)|ClientAreaPageCart)\x27/',$code))eval('use WHMCS\\Database\\Capsule; '.$code);
}
resetState();
$product=params();$product['id']=1;$product['servertype']='proxmox_custom';
WHMCS\Database\Capsule::$tables['tblproducts']=[$product,['id'=>2,'servertype'=>'cpanel']];
WHMCS\Database\Capsule::$tables['tblproductconfigoptions as o']=[['id'=>10,'optionname'=>'RAM|Memory','optiontype'=>1,'l.pid'=>1],['id'=>11,'optionname'=>'CPUCores|CPU','optiontype'=>1,'l.pid'=>1],['id'=>12,'optionname'=>'DiskSize|Disk','optiontype'=>4,'l.pid'=>1]];
WHMCS\Database\Capsule::$tables['tblproductconfigoptionssub']=[['id'=>21,'configid'=>10,'optionname'=>'2|2 GB'],['id'=>22,'configid'=>10,'optionname'=>'3|3 GB'],['id'=>23,'configid'=>11,'optionname'=>'2|2 Core'],['id'=>24,'configid'=>11,'optionname'=>'1|1 Core']];
WHMCS\Database\Capsule::$tables['tblcustomfields']=[];
$valid=['pid'=>1,'configoptions'=>[10=>22,11=>23,12=>20]];
$cases=[];
$cases['hideUnusedNSForProxmox']=$GLOBALS['reviewHooks']['ClientAreaPageCart'](['templatefile'=>'configureproduct','productinfo'=>['pid'=>1]])===['proxmoxHideNameServers'=>true];
$cases['keepNSForOtherProducts']=$GLOBALS['reviewHooks']['ClientAreaPageCart'](['templatefile'=>'configureproduct','productinfo'=>['pid'=>2]])===['proxmoxHideNameServers'=>false];
$cases['otherCartPagesUnchanged']=$GLOBALS['reviewHooks']['ClientAreaPageCart'](['templatefile'=>'viewcart'])===[];
$cases['windowsExactly2cpu3072mb20gb']=proxmox_custom_validateCartItem($valid)===[];
foreach(['ram'=>[10=>21],'cpu'=>[11=>24],'disk'=>[12=>19]] as $name=>$overrides){
    $item=$valid;$item['configoptions']=array_replace($item['configoptions'],$overrides);
    $minimum=['ram'=>'3 GB de memoria RAM','cpu'=>'2 núcleos','disk'=>'20 GB de almacenamiento'][$name];
    $cases['rejectBelowMinimum_'.$name]=proxmox_custom_validateCartItem($item)===['VPS: El sistema operativo que elegiste requiere al menos '.$minimum.'.'];
}
$_SESSION['cart']['products'][0]=$valid;$_SESSION['cart']['products'][0]['configoptions'][10]=21;
$actual=$GLOBALS['reviewHooks']['ShoppingCartValidateProductUpdate'](['i'=>0,'configoption'=>$valid['configoptions']]);
$cases['nativeSingularRequestAllowsCorrection2to3GB']=$actual===[];
$details=['correction2to3GB'=>$actual];
$_SESSION['cart']['products'][0]=$valid;$invalid=$valid['configoptions'];$invalid[10]=21;
$actual=$GLOBALS['reviewHooks']['ShoppingCartValidateProductUpdate'](['i'=>0,'configoption'=>$invalid]);
$cases['nativeSingularRequestRejectsDowngrade3to2GB']=count($actual)>0;
$details['downgrade3to2GB']=$actual;
$cases['pluralCompatibilityAccepted']=$GLOBALS['reviewHooks']['ShoppingCartValidateProductUpdate'](['i'=>0,'configoptions'=>$valid['configoptions']])===[];
$cases['singularInvalidOverridesPluralValid']=count($GLOBALS['reviewHooks']['ShoppingCartValidateProductUpdate'](['i'=>0,'configoption'=>$invalid,'configoptions'=>$valid['configoptions']]))>0;
$cases['singularValidOverridesPluralInvalid']=$GLOBALS['reviewHooks']['ShoppingCartValidateProductUpdate'](['i'=>0,'configoption'=>$valid['configoptions'],'configoptions'=>$invalid])===[];
$cases['malformedSingularCannotFallBackToValidPlural']=count($GLOBALS['reviewHooks']['ShoppingCartValidateProductUpdate'](['i'=>0,'configoption'=>'invalid','configoptions'=>$valid['configoptions']]))>0;
$cases['nullSingularCannotFallBackToValidPlural']=count($GLOBALS['reviewHooks']['ShoppingCartValidateProductUpdate'](['i'=>0,'configoption'=>null,'configoptions'=>$valid['configoptions']]))>0;
$_SESSION['cart']['products'][0]['configoptions']=$invalid;
$cases['checkoutStillRejectsInvalidWindows']=count($GLOBALS['reviewHooks']['ShoppingCartValidateCheckout']([]))>0;
foreach(['en_001'=>'The operating system you selected', 'es_ES'=>'El sistema operativo que elegiste', 'pt_PT'=>'O sistema operativo selecionado', 'pt_BR'=>'O sistema operacional que você escolheu', 'fr_FR'=>'Le système d’exploitation que vous avez choisi', 'de_DE'=>'Das ausgewählte Betriebssystem', 'it_IT'=>'Il sistema operativo che hai scelto', 'cs_CZ'=>'Pro vybraný operační systém', 'hu_HU'=>'A kiválasztott operációs rendszer', 'zh_TW'=>'您選擇的作業系統', 'zh_CN'=>'您选择的操作系统', 'unknown'=>'The operating system you selected'] as $locale=>$prefix) {
    Lang::$locale=$locale;$item=$valid;$item['configoptions'][11]=24;
    $actual=proxmox_custom_validateCartItem($item);
    $cases['resolvedLocale_'.$locale]=count($actual)===1&&str_starts_with($actual[0],'VPS: '.$prefix)&&str_contains($actual[0],'2');
    $cases['memoryUnits_'.$locale]=str_contains(proxmox_custom_minimumMessage('ramMB',3072),'3 GB')&&str_contains(proxmox_custom_minimumMessage('ramMB',512),'512 MB');
    $cases['diskUnits_'.$locale]=str_contains(proxmox_custom_minimumMessage('diskGB',20),'20 GB');
}
Lang::$locale='en_001';
$cases['englishMemoryMessage']=proxmox_custom_minimumMessage('ramMB',3072)==='The operating system you selected requires at least 3 GB of RAM.';
Lang::$locale='es_ES';
$cases['localeChangesInSameProcess']=proxmox_custom_minimumMessage('cpu',2)==='El sistema operativo que elegiste requiere al menos 2 núcleos.';
$result=['php'=>PHP_VERSION,'cases'=>$cases,'details'=>$details,'passed'=>count(array_filter($cases)),'total'=>count($cases)];
echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),PHP_EOL;
exit(in_array(false,$cases,true)?1:0);
