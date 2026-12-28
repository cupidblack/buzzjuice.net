JavaScript extension point for the Buzzjuice Payment Gateway Bridge.
The v18 browser handoff does not require a new JavaScript file because the existing
WoWonder Wo_CheckOutCard() flow can consume the JSON {status:200,success:true,url:...}
response from wow-pgb_init.php.
