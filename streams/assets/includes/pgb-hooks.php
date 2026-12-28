<?php
/** Streams-side public PGB compatibility and transport helpers. */
if (!function_exists('bzj_pgb_enabled')) {
    function bzj_pgb_enabled(){global $wo;return !empty($wo['config']['wow_payment'])&&$wo['config']['wow_payment']==='yes';}
}
if (!function_exists('wow_pgb_bridge')) {
    function wow_pgb_bridge($action='config',$payload=array()){
        global $wo;
        if($action==='config')return array('enabled'=>bzj_pgb_enabled(),'api_url'=>rtrim((string)($wo['config']['wow_api_url']??''),'/').'/wp-json/bzj-pgb/v1/orders');
        if($action==='request')return wow_pgb_bridge_request($payload);
        return null;
    }
}
if (!function_exists('pgb_streams_client')) { function pgb_streams_client($action='config',$payload=array()){return wow_pgb_bridge($action,$payload);} }
if (!function_exists('wow_pgb_bridge_request')) {
    function wow_pgb_bridge_request($payload){
        global $wo;
        $secret=trim((string)($wo['config']['wow_webhook_secret']??''));$api=rtrim((string)($wo['config']['wow_api_url']??''),'/').'/wp-json/bzj-pgb/v1/orders';
        if(!$secret||!filter_var($api,FILTER_VALIDATE_URL))return array('ok'=>false,'code'=>500,'message'=>'Payment bridge is not configured.');
        $body=json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);if($body===false)return array('ok'=>false,'code'=>500,'message'=>'Unable to encode payment request.');
        $ts=(string)time();$rid=(string)($payload['request_id']??'');$sig=base64_encode(hash_hmac('sha256',$ts."\n".$rid."\n".$body,$secret,true));
        $ch=curl_init($api);curl_setopt_array($ch,array(CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>array('Content-Type: application/json','Accept: application/json','X-BZJ-PGB-Timestamp: '.$ts,'X-BZJ-PGB-Request-ID: '.$rid,'X-BZJ-PGB-Signature: '.$sig),CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2));$res=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
        if($err||$code<200||$code>=300)return array('ok'=>false,'code'=>$code?:502,'message'=>'Payment bridge transport failure.','error'=>$err);
        $data=json_decode($res,true);if(!is_array($data))return array('ok'=>false,'code'=>502,'message'=>'Invalid payment bridge response.');
        if(empty($data['success'])||empty($data['payment_url']))return array('ok'=>false,'code'=>502,'message'=>$data['message']??'Payment order was not created.','response'=>$data);
        return array('ok'=>true,'code'=>200,'data'=>$data);
    }
}
