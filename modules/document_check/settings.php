<?php
// Shared by the authenticated status/extraction routes; never returns secrets to clients.
function dcSettings($root=null) {
 $root=$root?:dirname(__DIR__,2);
 $envFile=getenv('DOCUMENT_CHECK_ENV_FILE')?:getenv('JOB_AGENT_ENV_FILE');
 foreach (['document_check.php','job_agent.php'] as $file) {
  if (!$envFile && is_file($root.'/config/'.$file)) {
   $pointer=require $root.'/config/'.$file;
   if (is_array($pointer)) $envFile=$pointer['env_file']??null;
  }
 }
 $settings=$envFile&&is_readable($envFile)?@parse_ini_file($envFile,false,INI_SCANNER_RAW):[];
 if (!is_array($settings)) $settings=[];
 $key=getenv('OPENAI_API_KEY')?:($settings['OPENAI_API_KEY']??'');
 $model=getenv('DOCUMENT_CHECK_MODEL')?:($settings['DOCUMENT_CHECK_MODEL']??($settings['OPENAI_MODEL']??'gpt-4.1-mini'));
 return ['key'=>(string)$key,'model'=>(string)$model];
}
