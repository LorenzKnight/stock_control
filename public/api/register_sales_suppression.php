<?php
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesOutreachJobRepository;
require_once('../inc/cors.php');
require_once('../logic/stock_be.php');
header("Content-Type: application/json");
$response = ["success" => false, "message" => "Invalid request."];
try {
	if ($_SERVER["REQUEST_METHOD"] !== "POST") throw new Exception("Method not allowed.");
	$authUser = requireAuth();
	$userId = (int)($authUser["user_id"] ?? 0);
	if ($userId <= 0 || (!check_user_permission($userId, "root_access") && !check_user_permission($userId, "system_admin"))) throw new Exception("Permission denied.");
	$input = json_decode(file_get_contents("php://input"), true);
	if (!is_array($input)) $input = $_POST;
	$companyId = (int)($input["sales_company_id"] ?? 0);
	$contactId = (int)($input["sales_contact_id"] ?? 0);
	$reason = strtoupper(trim((string)($input["reason"] ?? "OPT_OUT")));
	if ($companyId <= 0 || $contactId <= 0 || !in_array($reason, ["OPT_OUT", "DO_NOT_CONTACT"], true)) throw new InvalidArgumentException("Invalid suppression request.");
	$company = (new SalesCompanyRepository())->findById($companyId);
	$contact = (new SalesContactRepository())->findById($contactId);
	if ($company === null || $contact === null || (int)($contact["sales_company_id"] ?? 0) !== $companyId) throw new Exception("Contact not found for company.");
	$email = mb_strtolower(trim((string)($contact["email"] ?? "")));
	if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException("Contact has no valid email.");
	// Audited by created_by/reason/timestamp in suppression row;
	// transaction also marks contact do_not_contact.
	if (!(new SalesOutreachJobRepository())->suppressEmail($email, $reason, $companyId, $contactId, $userId)) throw new RuntimeException("Could not register suppression.");
	$response = ["success" => true, "message" => "Suppression registered.", "data" => ["sales_company_id" => $companyId, "sales_contact_id" => $contactId, "reason" => $reason]];
} catch (InvalidArgumentException $e) {
	$response["message"] = $e->getMessage();
} catch (Throwable $e) {
	error_log("[AI Sales] register suppression failed: " . (new ReflectionClass($e))->getShortName());
	$response["message"] = "Could not register suppression.";
}
echo json_encode($response);
exit;
