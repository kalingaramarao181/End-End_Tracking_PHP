<?php
// Install at modules/mobile/push_routes.php. Authenticated device ownership only.
require_once __DIR__.'/../../middleware/auth.php';
require_once __DIR__.'/../../middleware/role.php';
$user=authenticate();
header('Content-Type: application/json');header('Cache-Control: no-store');
$method=$_SERVER['REQUEST_METHOD'];
if(($request??parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH))!=='/mobile/push/devices'){http_response_code(404);echo json_encode(['error'=>'Not found.']);exit;}
try{
 if(!in_array($method,['POST','DELETE'],true)){http_response_code(405);header('Allow: POST, DELETE');exit;}
 if((int)($_SERVER['CONTENT_LENGTH']??0)>8192)throw new InvalidArgumentException('Request too large.');
 $raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new InvalidArgumentException('Request too large.');
 $body=json_decode($raw,true,8,JSON_THROW_ON_ERROR);$id=$body['installation_id']??'';
 if(!is_string($id)||!preg_match('/^[a-f0-9-]{36}$/i',$id))throw new InvalidArgumentException('Invalid installation.');
 $installation=hash('sha256',$id);$uid=(int)$user['id'];
 if($method==='DELETE'){$q=$conn->prepare('DELETE FROM mobile_push_devices WHERE installation_hash=? AND user_id=?');$q->bind_param('si',$installation,$uid);$q->execute();echo json_encode(['success'=>true]);exit;}
 requirePermission('chat_notifications','can_view');
 $token=$body['token']??'';if(!is_string($token)||strlen($token)<20||strlen($token)>4096||preg_match('/\s/',$token))throw new InvalidArgumentException('Invalid notification token.');
 // authenticate() already verified this same JWT signature and expiry.
 preg_match('/Bearer\s+(.*)$/i',getAuthorizationHeader(),$m);$jwt=verifyJWT(trim($m[1]??''));
 $expiry=(int)($jwt->exp??0);if($expiry<=time())throw new InvalidArgumentException('Sign in again.');
 $expires=gmdate('Y-m-d H:i:s',min($expiry,time()+7*86400));$hash=hash('sha256',$token);
 $count=$conn->prepare('SELECT COUNT(*) total FROM mobile_push_devices WHERE user_id=? AND installation_hash<>? AND expires_at>UTC_TIMESTAMP()');$count->bind_param('is',$uid,$installation);$count->execute();
 if((int)$count->get_result()->fetch_assoc()['total']>=10){http_response_code(429);echo json_encode(['error'=>'Too many registered phones. Ask your administrator to remove an old registration.']);exit;}
 $conn->begin_transaction();
 $delete=$conn->prepare('DELETE FROM mobile_push_devices WHERE token_hash=? AND installation_hash<>?');$delete->bind_param('ss',$hash,$installation);$delete->execute();
 $current=$conn->prepare('SELECT COALESCE(MAX(id),0) latest FROM chat_notifications WHERE user_id=?');$current->bind_param('i',$uid);$current->execute();$latest=(int)$current->get_result()->fetch_assoc()['latest'];
 $q=$conn->prepare('INSERT INTO mobile_push_devices(installation_hash,user_id,token,token_hash,expires_at,last_notification_id,created_at,updated_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_notification_id=IF(user_id=VALUES(user_id),last_notification_id,VALUES(last_notification_id)),user_id=VALUES(user_id),token=VALUES(token),token_hash=VALUES(token_hash),expires_at=VALUES(expires_at),updated_at=UTC_TIMESTAMP()');
 $q->bind_param('sisssi',$installation,$uid,$token,$hash,$expires,$latest);$q->execute();$conn->commit();echo json_encode(['success'=>true]);
}catch(InvalidArgumentException|JsonException $e){http_response_code(422);echo json_encode(['error'=>'Invalid notification registration.']);}
catch(Throwable $e){try{$conn->rollback();}catch(Throwable $ignored){}http_response_code(503);echo json_encode(['error'=>'Phone notifications are not configured on the server yet.']);}
