<?php
require_once __DIR__.'/../../middleware/auth.php';require_once __DIR__.'/../../middleware/role.php';require_once __DIR__.'/analysis.php';
header('Content-Type: application/json');header('Cache-Control: no-store');
function cfReply($code,$message){http_response_code($code);echo json_encode(['success'=>false,'message'=>$message]);exit;}
authenticate();requirePermission('recruiting','can_view');
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);$method=$_SERVER['REQUEST_METHOD'];
if(!in_array($path,['/candidate-fit/status','/candidate-fit/analyze'],true))cfReply(404,'Route not found.');
if(($path==='/candidate-fit/status'&&$method!=='GET')||($path==='/candidate-fit/analyze'&&$method!=='POST'))cfReply(405,'Method not allowed.');
$settings=cfSettings();$ready=strlen($settings['key'])>20&&function_exists('curl_init');
if($path==='/candidate-fit/status'){echo json_encode(['data'=>['aiReady'=>$ready,'model'=>$settings['model']]]);exit;}
requirePermission('recruiting','can_create');
if(!$ready)cfReply(503,'Configure OPENAI_API_KEY in the private PHP server .env and enable cURL.');
if((int)($_SERVER['CONTENT_LENGTH']??0)>350000)cfReply(413,'The supplied text is too large.');
if(stripos($_SERVER['CONTENT_TYPE']??'','application/json')!==0)cfReply(415,'JSON required.');
try{$input=cfInput(json_decode(file_get_contents('php://input',false,null,0,350001),true));}catch(InvalidArgumentException $e){cfReply(422,$e->getMessage());}
$lock=fopen(sys_get_temp_dir().'/e2e-candidate-fit-'.hash('sha256',__DIR__.':'.authUser()['id']).'.rate','c+');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))cfReply(429,'An analysis is already running. Please wait.');
$rate=json_decode(stream_get_contents($lock),true);if(!is_array($rate)||($rate['since']??0)<time()-60)$rate=['since'=>time(),'count'=>0];
if($rate['count']>=6)cfReply(429,'Please wait a minute before another analysis.');$rate['count']++;rewind($lock);ftruncate($lock,0);fwrite($lock,json_encode($rate));fflush($lock);
try{$result=cfAnalyze($input,$settings);echo json_encode(['data'=>$result],JSON_INVALID_UTF8_SUBSTITUTE);}catch(Throwable $e){$code=in_array($e->getCode(),[502,503],true)?$e->getCode():502;cfReply($code,$code===502?'Analysis could not finish. Please retry.':$e->getMessage());}finally{flock($lock,LOCK_UN);fclose($lock);}
