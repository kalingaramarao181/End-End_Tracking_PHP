<?php
if (preg_match('#^/mobile/push(?:/|$)#', $request ?? parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
 require __DIR__.'/push_routes.php';exit;
}

// Optional mobile bridge for the existing InterviewReady/Techfetch Edge functions.
// PHP remains the only API origin seen by the mobile app. No client API keys.
require_once __DIR__.'/../../middleware/auth.php';
require_once __DIR__.'/../../middleware/role.php';
$mobileUser=authenticate();
requirePermission('recruiting','can_view');
requirePermission('recruiting','can_create');
header('Content-Type: application/json');
header('Cache-Control: no-store');
$path=$request??parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(!preg_match('#^/mobile/ai/(ai-assist|techfetch-search)$#',$path,$matches)){
 http_response_code(404);echo json_encode(['error'=>'Mobile route not found.']);exit;
}
if(!in_array($_SERVER['REQUEST_METHOD'],['GET','POST'],true)){
 http_response_code(405);header('Allow: GET, POST');echo json_encode(['error'=>'Method not allowed.']);exit;
}
try{
 $rateFile=sys_get_temp_dir().'/e2e-mobile-ai-'.hash('sha256',__DIR__.':'.(int)$mobileUser['id']);
 $rate=fopen($rateFile,'c+');
 if(!$rate||!flock($rate,LOCK_EX|LOCK_NB)){http_response_code(429);echo json_encode(['error'=>'An AI request is already running.']);exit;}
 $state=json_decode(stream_get_contents($rate),true)?:[];$now=time();
 $calls=array_values(array_filter($state,fn($t)=>is_int($t)&&$t>$now-60));
 if(count($calls)>=6){http_response_code(429);header('Retry-After: 60');echo json_encode(['error'=>'Please wait before starting another AI request.']);exit;}
 $calls[]=$now;rewind($rate);ftruncate($rate,0);fwrite($rate,json_encode($calls));fflush($rate);
 $configPath=dirname(__DIR__,2).'/config/mobile_ai.php';
 $config=is_file($configPath)?require $configPath:[];
 $url=rtrim($config['url']??'','/');$key=$config['anon_key']??'';
 if(!preg_match('#^https://[a-z0-9-]+\.supabase\.co$#',$url)||!$key){
  http_response_code(503);echo json_encode(['error'=>'The mobile AI bridge is not configured. Ask your administrator.']);exit;
 }
 if((int)($_SERVER['CONTENT_LENGTH']??0)>1048576)throw new LengthException();
 $body=file_get_contents('php://input',false,null,0,1048577);
 if(strlen($body)>1048576)throw new LengthException();
 $endpoint=$url.'/functions/v1/'.$matches[1];
 if($_SERVER['REQUEST_METHOD']==='GET')$endpoint.='?probe=1';
 $ch=curl_init($endpoint);
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>130,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$key,'apikey: '.$key],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
 if($_SERVER['REQUEST_METHOD']==='POST'){json_decode($body,true,512,JSON_THROW_ON_ERROR);curl_setopt($ch,CURLOPT_POST,true);curl_setopt($ch,CURLOPT_POSTFIELDS,$body);}
 $response=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 if($response===false||!$status)throw new RuntimeException();
 if(strlen($response)>4194304)throw new RuntimeException();
 json_decode($response,true,512,JSON_THROW_ON_ERROR);
 http_response_code($status);echo $response;
}catch(LengthException $e){http_response_code(413);echo json_encode(['error'=>'Request is too large.']);}
catch(JsonException $e){http_response_code(422);echo json_encode(['error'=>'Invalid JSON data.']);}
catch(Throwable $e){http_response_code(502);echo json_encode(['error'=>'The mobile AI service is unavailable. Try again later.']);}
finally{if(isset($rate)&&is_resource($rate)){flock($rate,LOCK_UN);fclose($rate);}}
