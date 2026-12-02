<?php
// Optional pointer to a PRIVATE worker .env file. This file contains no secrets.
function jobAgentSettings($envFile=null){
    $settings=[];
    if($envFile && is_string($envFile) && is_file($envFile) && is_readable($envFile)){
        // Only gateway settings are retained; the OpenAI key is never forwarded to PHP clients.
        $parsed=parse_ini_file($envFile,false,INI_SCANNER_RAW);
        if(is_array($parsed))foreach(['JOB_AGENT_URL','JOB_AGENT_TOKEN'] as $key)if(isset($parsed[$key]))$settings[$key]=(string)$parsed[$key];
    }
    foreach(['JOB_AGENT_URL','JOB_AGENT_TOKEN'] as $key){$value=getenv($key);if($value!==false&&$value!=='')$settings[$key]=$value;}
    return $settings;
}
