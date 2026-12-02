<?php
require_once __DIR__.'/../../middleware/auth.php';
require_once __DIR__.'/../../middleware/role.php';
require_once __DIR__.'/extraction.php';
authenticate();requirePermission('recruiting','can_view');
header('Cache-Control: no-store');header('Content-Type: application/json');
function dcReply($code,$message){http_response_code($code);echo json_encode(['success'=>false,'message'=>$message]);exit;}
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(!in_array($path,['/document-check/status','/document-check/extract'],true))dcReply(404,'Route not found.');
$method=$_SERVER['REQUEST_METHOD'];if(($path==='/document-check/status'&&$method!=='GET')||($path==='/document-check/extract'&&$method!=='POST'))dcReply(405,'Method not allowed.');
$envFile=getenv('DOCUMENT_CHECK_ENV_FILE')?:getenv('JOB_AGENT_ENV_FILE');
if(!$envFile&&is_file(__DIR__.'/../../config/job_agent.php')){$pointer=require __DIR__.'/../../config/job_agent.php';$envFile=is_array($pointer)?($pointer['env_file']??null):null;}
$settings=$envFile&&is_readable($envFile)?@parse_ini_file($envFile,false,INI_SCANNER_RAW):[];
$key=getenv('OPENAI_API_KEY')?:($settings['OPENAI_API_KEY']??'');
$model=getenv('DOCUMENT_CHECK_MODEL')?:($settings['DOCUMENT_CHECK_MODEL']??($settings['OPENAI_MODEL']??'gpt-4.1-mini'));
if($path==='/document-check/status'){echo json_encode(['data'=>['aiReady'=>strlen($key)>20&&function_exists('curl_init')]]);exit;}
requirePermission('recruiting','can_create');
if(strlen($key)<20||!function_exists('curl_init'))dcReply(503,'AI assistance is not configured. Local OCR remains available.');
if((int)($_SERVER['CONTENT_LENGTH']??0)>3500000)dcReply(413,'Document preview is too large for AI assistance.');
if(stripos($_SERVER['CONTENT_TYPE']??'','application/json')!==0)dcReply(415,'JSON required.');
$input=json_decode(file_get_contents('php://input',false,null,0,3500001),true);
if(!is_array($input)||($input['consent']??false)!==true||!in_array($input['side']??'', ['front','back'],true))dcReply(422,'Select a document side and allow AI processing.');
$image=$input['image']??'';
if(!is_string($image)||!preg_match('#^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$#D',$image,$match))dcReply(422,'A rasterised document preview is required.');
$bytes=base64_decode($match[2],true);$info=$bytes!==false?@getimagesizefromstring($bytes):false;
if(!$info||strlen($bytes)>2500000||$info[0]*$info[1]>6000000||!in_array($info['mime'],['image/jpeg','image/png'],true))dcReply(422,'Invalid document preview.');
// Per-account metadata only: serialize requests and allow at most 12/minute. No document is persisted.
$id=(int)authUser()['id'];$lock=fopen(sys_get_temp_dir().'/e2e-doccheck-'.hash('sha256',__DIR__.':'.$id).'.rate','c+');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))dcReply(429,'An extraction is already running. Please wait.');
$rate=json_decode(stream_get_contents($lock),true)?:['start'=>time(),'count'=>0];if(time()-$rate['start']>=60)$rate=['start'=>time(),'count'=>0];
if($rate['count']>=12){flock($lock,LOCK_UN);fclose($lock);dcReply(429,'Please wait a minute before another AI extraction.');}
$rate['count']++;ftruncate($lock,0);rewind($lock);fwrite($lock,json_encode($rate));fflush($lock);
$handle=curl_init('https://api.openai.com/v1/responses');
curl_setopt_array($handle,[CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode(dcPayload($input['side'],$image,$model)),CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>70,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
$raw=curl_exec($handle);$code=(int)curl_getinfo($handle,CURLINFO_HTTP_CODE);curl_close($handle);flock($lock,LOCK_UN);fclose($lock);
if($raw===false||$code!==200){if($code===401)dcReply(503,'The server OpenAI key is expired or invalid. Replace OPENAI_API_KEY in the private .env file.');if($code===429)dcReply(503,'OpenAI quota or rate limit reached. Check the server account billing and retry.');dcReply(502,'AI extraction could not finish. Check the server key, quota and model, or enter printed values manually.');}
try{$fullText='';$fields=dcFields(json_decode($raw,true)?:[],$input['side'],$fullText);}catch(Throwable $e){dcReply(502,'AI could not read reliable fields. Local OCR values were kept.');}
echo json_encode(['data'=>['fields'=>$fields,'text'=>$fullText,'method'=>'openai_image']]);
