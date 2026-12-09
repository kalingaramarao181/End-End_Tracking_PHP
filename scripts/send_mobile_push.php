<?php
// CLI only. Install at scripts/send_mobile_push.php, schedule every minute.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/config/db.php';
function pushRequest($url,$headers,$body){
 $h=curl_init($url);curl_setopt_array($h,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
 $raw=curl_exec($h);$status=curl_getinfo($h,CURLINFO_RESPONSE_CODE);curl_close($h);return [$status,json_decode($raw?:'{}',true)?:[]];
}
function pushAccessToken($config){
 $encode=fn($s)=>rtrim(strtr(base64_encode($s),'+/','-_'),'=');$now=time();
 $head=$encode(json_encode(['alg'=>'RS256','typ'=>'JWT']));$body=$encode(json_encode(['iss'=>$config['client_email'],'scope'=>'https://www.googleapis.com/auth/firebase.messaging','aud'=>'https://oauth2.googleapis.com/token','iat'=>$now,'exp'=>$now+3500]));
 if(!openssl_sign($head.'.'.$body,$signature,$config['private_key'],OPENSSL_ALGO_SHA256))throw new RuntimeException('Signing failed.');
 [$status,$response]=pushRequest('https://oauth2.googleapis.com/token',['Content-Type: application/x-www-form-urlencoded'],http_build_query(['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$head.'.'.$body.'.'.$encode($signature)]));
 if($status!==200||empty($response['access_token']))throw new RuntimeException('Firebase authorization failed.');return $response['access_token'];
}
function pushAllowed($conn,$user){
 if($user['status']!=='Active'||$user['position_status']!=='Active')return false;if((int)$user['position_id']===1)return true;
 $q=$conn->prepare("SELECT COALESCE(up.can_view,p.can_view,0) allowed FROM resources r LEFT JOIN permissions p ON p.resource_id=r.id AND p.position_id=? LEFT JOIN user_permissions up ON up.resource_id=r.id AND up.user_id=? WHERE r.resource_name='chat_notifications' AND r.status='Active' LIMIT 1");$q->bind_param('ii',$user['position_id'],$user['user_id']);$q->execute();return !empty($q->get_result()->fetch_assoc()['allowed']);
}
$lock=fopen(sys_get_temp_dir().'/e2e-mobile-push-'.hash('sha256',__DIR__).'.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit;
try{
 $credentials=getenv('GOOGLE_APPLICATION_CREDENTIALS');if(!$credentials||!is_readable($credentials))throw new RuntimeException('Set GOOGLE_APPLICATION_CREDENTIALS to a private service-account JSON path.');
 $config=json_decode(file_get_contents($credentials),true,16,JSON_THROW_ON_ERROR);
 if(empty($config['private_key'])||empty($config['client_email'])||!preg_match('/^[a-z0-9-]+$/',$config['project_id']??''))throw new RuntimeException('Invalid Firebase configuration.');
 $access=pushAccessToken($config);$sent=0;
 $conn->query('DELETE FROM mobile_push_devices WHERE expires_at<=UTC_TIMESTAMP()');
 $devices=$conn->query('SELECT d.*,u.position_id,u.status,p.status position_status FROM mobile_push_devices d JOIN users u ON u.id=d.user_id LEFT JOIN positions p ON p.id=u.position_id ORDER BY d.updated_at DESC LIMIT 500')->fetch_all(MYSQLI_ASSOC);
 foreach($devices as $device){
  if(!pushAllowed($conn,$device))continue;
  $q=$conn->prepare("SELECT n.* FROM chat_notifications n WHERE n.user_id=? AND n.id>? ORDER BY n.id LIMIT 20");$q->bind_param('ii',$device['user_id'],$device['last_notification_id']);$q->execute();$notifications=$q->get_result()->fetch_all(MYSQLI_ASSOC);
  foreach($notifications as $n){
   $deliver=!$n['is_read'];
   if($deliver&&!empty($n['conversation_id'])){$m=$conn->prepare("SELECT user_id FROM chat_members WHERE user_id=? AND conversation_id=? AND status='active' AND muted_at IS NULL");$m->bind_param('ii',$device['user_id'],$n['conversation_id']);$m->execute();$deliver=(bool)$m->get_result()->fetch_assoc();}
   if($deliver){
    $payload=['message'=>['token'=>$device['token'],'notification'=>['title'=>'E2E Tracking Services','body'=>'You have a new workspace update. Open the app to view it.'],'data'=>['notification_id'=>(string)$n['id']],'android'=>['ttl'=>'300s','notification'=>['channel_id'=>'e2e-workspace','visibility'=>'PRIVATE','tag'=>'e2e-'.(string)$n['id']]]]];
    [$status,$result]=pushRequest('https://fcm.googleapis.com/v1/projects/'.$config['project_id'].'/messages:send',['Content-Type: application/json','Authorization: Bearer '.$access],json_encode($payload));
    if($status!==200){$unregistered=false;foreach($result['error']['details']??[] as $detail)if(($detail['errorCode']??'')==='UNREGISTERED')$unregistered=true;
     if($unregistered){$delete=$conn->prepare('DELETE FROM mobile_push_devices WHERE installation_hash=? AND token_hash=?');$delete->bind_param('ss',$device['installation_hash'],$device['token_hash']);$delete->execute();}break;
    }$sent++;
   }
   $update=$conn->prepare('UPDATE mobile_push_devices SET last_notification_id=? WHERE installation_hash=? AND user_id=? AND token_hash=?');$update->bind_param('isis',$n['id'],$device['installation_hash'],$device['user_id'],$device['token_hash']);$update->execute();
  }
 }
 echo 'Push notifications accepted: '.$sent.PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,"Mobile push worker unavailable. Check database, private Firebase configuration and network access.\n");exit(1);}
finally{flock($lock,LOCK_UN);fclose($lock);}
