<?php
// Deploy as modules/job_agent/routes.php in the existing E2E PHP backend.
require_once __DIR__.'/../../middleware/auth.php';
require_once __DIR__.'/../../middleware/role.php';
require_once __DIR__.'/config.php';
authenticate();
requirePermission('recruiting','can_view');
$method=$_SERVER['REQUEST_METHOD'];
if($method==='POST') requirePermission('recruiting','can_create');
header('Cache-Control: no-store');
function jobAgentReply($code,$message){http_response_code($code);echo json_encode(['success'=>false,'message'=>$message]);exit;}
$route=substr(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH),strlen('/job-agent'));
if(!in_array($method,['GET','POST'],true)||!preg_match('#^/(status|runs(?:/[a-f0-9-]{36}(?:/(?:prepare|submit|cancel|delete))?)?)$#D',$route))jobAgentReply(404,'Job Agent route not found.');
$envFile=getenv('JOB_AGENT_ENV_FILE')?:null;
$pointer=__DIR__.'/../../config/job_agent.php';
if(!$envFile&&is_file($pointer)){$settings=require $pointer;if(is_array($settings))$envFile=$settings['env_file']??null;}
$settings=jobAgentSettings($envFile);
$base=rtrim($settings['JOB_AGENT_URL']??'','/');$secret=$settings['JOB_AGENT_TOKEN']??'';
if(!$base||strlen($secret)<32)jobAgentReply(503,'Job Application Agent needs a private automation worker. Configure JOB_AGENT_URL and JOB_AGENT_TOKEN on the PHP server.');
$url=parse_url($base);
if(!$url||!isset($url['host'])||isset($url['user'])||isset($url['pass'])||isset($url['query'])||isset($url['fragment'])||!($url['scheme']==='https'||($url['scheme']==='http'&&in_array($url['host'],['127.0.0.1','localhost'],true))))jobAgentReply(503,'Worker URL must use HTTPS or local loopback HTTP.');
if(!function_exists('curl_init'))jobAgentReply(503,'Enable PHP cURL for the private worker gateway.');
$body='';if($method==='POST'){
 if((int)($_SERVER['CONTENT_LENGTH']??0)>600000)jobAgentReply(413,'Job Agent request is too large.');
 $body=file_get_contents('php://input',false,null,0,600001);if(strlen($body)>600000)jobAgentReply(413,'Job Agent request is too large.');
 if(stripos($_SERVER['CONTENT_TYPE']??'','application/json')!==0||!is_array(json_decode($body,true)))jobAgentReply(422,'A JSON request body is required.');
}
$handle=curl_init($base.$route);$headers=['Content-Type: application/json','Authorization: Bearer '.$secret,'X-E2E-User: '.(int)authUser()['id']];
curl_setopt_array($handle,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS]);
if($method==='POST')curl_setopt($handle,CURLOPT_POSTFIELDS,$body);
$result=curl_exec($handle);$code=(int)curl_getinfo($handle,CURLINFO_HTTP_CODE);curl_close($handle);
if($result===false||$code<200||$code>=600)jobAgentReply(503,'The private automation worker is unavailable. Check its service and gateway settings.');
if(strlen($result)>12000000||!is_array(json_decode($result,true)))jobAgentReply(502,'The automation worker returned an invalid response.');
http_response_code($code);echo $result;