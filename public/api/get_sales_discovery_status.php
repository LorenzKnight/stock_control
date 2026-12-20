<?php
use App\AiSales\SalesDiscoveryJobRepository;
require_once('../inc/cors.php'); require_once('../logic/stock_be.php');
header("Content-Type: application/json");

function ai_sales_discovery_auth(): int {
	$authUser=requireAuth(); $userId=(int)($authUser["user_id"]??0);
	if($userId<=0) throw new Exception("Unauthorized access.");
	if(!check_user_permission($userId,"root_access")&&!check_user_permission($userId,"system_admin")) throw new Exception("Permission denied.");
	return $userId;
}
function ai_sales_discovery_error(Throwable $e): void {
	$message=$e->getMessage(); $status=500;
	if($e instanceof InvalidArgumentException)$status=400;
	elseif($message==="Permission denied.")$status=403;
	elseif($message==="Unauthorized access.")$status=401;
	elseif($message==="Method not allowed.")$status=405;
	elseif($message==="Discovery job not found.")$status=404;
	http_response_code($status);
	error_log("AI Sales discovery failed [".get_class($e)."] status=".$status);
	echo json_encode(["success"=>false,"message"=>$status>=500?"Could not process prospect discovery. Please try again.":$message],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}

try{
	if($_SERVER["REQUEST_METHOD"]!=="GET") throw new Exception("Method not allowed.");
	$userId=ai_sales_discovery_auth();
	$jobId=(int)($_GET["job_id"]??0);
	if($jobId<=0) throw new InvalidArgumentException("Invalid discovery job ID.");
	$job=(new SalesDiscoveryJobRepository())->findForUser($jobId,$userId);
	if($job===null) throw new Exception("Discovery job not found.");
	echo json_encode(["success"=>true,"data"=>SalesDiscoveryJobRepository::publicView($job)],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){ai_sales_discovery_error($e);}
exit;
