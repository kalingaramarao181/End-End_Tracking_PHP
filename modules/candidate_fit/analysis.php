<?php
// Port of CandidateFitAnalyzer 0d3508e. Prompt/model settings intentionally preserved.
function cfSettings($root=null) {
 $root=$root?:dirname(__DIR__,2);$file=getenv('CANDIDATE_FIT_ENV_FILE')?:getenv('DOCUMENT_CHECK_ENV_FILE')?:getenv('JOB_AGENT_ENV_FILE');
 foreach(['candidate_fit.php','document_check.php','job_agent.php'] as $name)if(!$file&&is_file($root.'/config/'.$name)){$p=require $root.'/config/'.$name;if(is_array($p))$file=$p['env_file']??null;}
 $env=$file&&is_readable($file)?@parse_ini_file($file,false,INI_SCANNER_RAW):[];if(!is_array($env))$env=[];
 return ['key'=>(string)(getenv('OPENAI_API_KEY')?:($env['OPENAI_API_KEY']??'')),'model'=>(string)(getenv('CANDIDATE_FIT_MODEL')?:($env['CANDIDATE_FIT_MODEL']??'gpt-4o-mini'))];
}
function cfInput($body) {
 if(!is_array($body))throw new InvalidArgumentException('Resume and requirement text are required.');
 $out=[];foreach(['resumeText','requirementText','linkedinText'] as $key){$value=$body[$key]??'';if(!is_string($value)||strlen($value)>100000)throw new InvalidArgumentException('Each document must contain at most 100,000 UTF-8 bytes.');if(!preg_match('//u',$value))throw new InvalidArgumentException('Document text must use valid UTF-8.');$out[$key]=trim($value);}
 if($out['resumeText']===''||$out['requirementText']==='')throw new InvalidArgumentException('Resume and requirement text are required.');return $out;
}
function cfPayload($input,$model='gpt-4o-mini') {
 $parts=["<job_requirement>\n".$input['requirementText']."\n</job_requirement>","<resume>\n".$input['resumeText']."\n</resume>"];
 if($input['linkedinText']!=='')$parts[]="<linkedin_profile>\n".$input['linkedinText']."\n</linkedin_profile>";
 $parts[]='Analyze the candidate as instructed. Return strict JSON only.';$message=implode("\n\n",$parts);
 return ['model'=>$model,'temperature'=>0,'max_tokens'=>4096,'store'=>false,'response_format'=>['type'=>'json_object'],'messages'=>[['role'=>'system','content'=>file_get_contents(__DIR__.'/prompt.txt')],['role'=>'user','content'=>$message]]];
}
function cfScore($value){if(!is_numeric($value))return 0;return max(0,min(100,(int)round((float)$value)));}
function cfStrings($value){if(!is_array($value))return [];return array_values(array_filter(array_map(function($v){return is_scalar($v)?(string)$v:'';},$value),function($v){return $v!=='';}));}
function cfValidate($p) {
 if(!is_array($p)||!isset($p['category_scores'])||!is_array($p['category_scores'])||!isset($p['requirements_breakdown'])||!is_array($p['requirements_breakdown']))throw new RuntimeException('Analysis returned an unexpected format.');
 if(!in_array($p['recommendation']??'', ['Strong Fit','Good Fit','Borderline','Not a Fit'],true))throw new RuntimeException('Analysis returned an invalid recommendation.');
 $stats=cfStrings($p['key_statistics']??[]);if(count($stats)<2||count($stats)>3)throw new RuntimeException('Analysis returned the wrong number of key statistics.');
 $questions=cfStrings($p['interview_questions']??[]);if(count($questions)!==5)throw new RuntimeException('Analysis returned incomplete interview questions.');
 $result=['overall_match_percent'=>cfScore($p['overall_match_percent']??0),'resume_match_percent'=>cfScore($p['resume_match_percent']??0),'linkedin_match_percent'=>isset($p['linkedin_match_percent'])?cfScore($p['linkedin_match_percent']):null,'category_scores'=>[],'requirements_breakdown'=>[]];
 foreach(['required_skills','preferred_skills','years_of_experience','education_certifications','domain_industry_experience'] as $key)$result['category_scores'][$key]=cfScore($p['category_scores'][$key]??0);
 foreach($p['requirements_breakdown'] as $r){if(!is_array($r))throw new RuntimeException('Invalid requirement row.');$result['requirements_breakdown'][]=['requirement'=>is_string($r['requirement']??null)?$r['requirement']:'','priority'=>($r['priority']??'')==='nice-to-have'?'nice-to-have':'must-have','status'=>in_array($r['status']??'', ['met','partial','not_met'],true)?$r['status']:'not_met','evidence'=>is_string($r['evidence']??null)?$r['evidence']:'','source'=>in_array($r['source']??'', ['resume','linkedin','both','none'],true)?$r['source']:'none'];}
 foreach(['matched_skills','missing_skills','inconsistencies','red_flags'] as $key)$result[$key]=cfStrings($p[$key]??[]);
 $result['recommendation']=$p['recommendation'];$result['key_statistics']=$stats;$result['summary']=is_string($p['summary']??null)?$p['summary']:'';$result['interview_questions']=$questions;return $result;
}
function cfParse($body) {
 if(!is_array($body))throw new RuntimeException('Empty analysis response.');$choice=$body['choices'][0]??[];
 if(($choice['finish_reason']??'')!=='stop'||!empty($choice['message']['refusal']))throw new RuntimeException('Analysis was incomplete or refused.');
 $text=$choice['message']['content']??'';if(!is_string($text)||$text==='')throw new RuntimeException('Empty analysis response.');
 $text=trim(preg_replace('/^```(?:json)?\s*|\s*```$/','',$text));$parsed=json_decode($text,true);
 if(!is_array($parsed)){$start=strpos($text,'{');$end=strrpos($text,'}');if($start===false||$end===false)throw new RuntimeException('Could not parse analysis output.');$parsed=json_decode(substr($text,$start,$end-$start+1),true);}
 return cfValidate($parsed);
}
function cfAnalyze($input,$settings) {
 for($attempt=0;$attempt<2;$attempt++){
  $h=curl_init('https://api.openai.com/v1/chat/completions');$bytes=0;
  curl_setopt_array($h,[CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$settings['key'],'Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode(cfPayload($input,$settings['model'])),CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>65,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_NOPROGRESS=>false,CURLOPT_PROGRESSFUNCTION=>function($handle,$total,$downloaded)use(&$bytes){$bytes=$downloaded;return $downloaded>1500000?1:0;}]);
  $raw=curl_exec($h);$code=curl_getinfo($h,CURLINFO_HTTP_CODE);curl_close($h);
  if($raw===false)throw new RuntimeException('The analysis service could not be reached. Please retry.',502);
  if($code!==200){if($code===401)throw new RuntimeException('The server OpenAI key is invalid. Ask your administrator to update the private .env.',503);if($code===429)throw new RuntimeException('OpenAI quota or rate limit reached. Please try again later.',503);throw new RuntimeException('The analysis service returned HTTP '.$code.'. Please retry.',502);}
  try{$result=cfParse(json_decode($raw,true));if($input['linkedinText']===''){$result['linkedin_match_percent']=null;$result['inconsistencies']=[];}return $result;}catch(RuntimeException $e){if($attempt===1)throw new RuntimeException('AI returned incomplete analysis. Please retry.',502);}
 }
}
