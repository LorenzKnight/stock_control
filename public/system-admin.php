<?php require_once('logic/stock_be.php'); ?>
<?php include('logic/mini_language_switcher.php'); ?>

<?php
// Asset versions
$stylesVersion = filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/styles.css');
// styles.css only @imports sys-admin.css without a version,
// so a sys-admin.css-only change would keep serving the
// cached copy next to freshly versioned JS. Version it
// explicitly below (after styles.css, so it wins).
$sysAdminStylesVersion = filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/sys-admin.css');
$functionsVersion = filemtime($_SERVER['DOCUMENT_ROOT'] . '/js/functions.js');
$aiSalesVersion = filemtime($_SERVER['DOCUMENT_ROOT'] . '/js/sys-admin/aiSales.js');
$actionsVersion = filemtime($_SERVER['DOCUMENT_ROOT'] . '/js/actions.js');
$realtimeVersion = filemtime($_SERVER['DOCUMENT_ROOT'] . '/js/realtimeClient.js');
$checkPermissionVersion = filemtime($_SERVER['DOCUMENT_ROOT'] . '/js/checkPermission.js');
?>

<!DOCTYPE html>
<html class="no-js" lang="sw">

<head>
	<meta charset="utf-8">
	<meta http-equiv="X-UA-Compatible" content="IE=edge">
	<link rel="icon" type="image/png" href="images/sys-img/asc-favicon.png" />
	<title>All Stock Control</title>
	<meta name="description" content="">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<link rel="stylesheet" href="css/styles.css?v=<?= $stylesVersion ?>">
	<link rel="stylesheet" href="css/sys-admin.css?v=<?= $sysAdminStylesVersion ?>">
	<script defer src="js/functions.js?v=<?= $functionsVersion ?>"></script>
	<script defer src="js/sys-admin/aiSales.js?v=<?= $aiSalesVersion ?>"></script>
	<script defer src="js/actions.js?v=<?= $actionsVersion ?>"></script>
	<script defer src="js/realtimeClient.js?v=<?= $realtimeVersion ?>"></script>
	<script defer src="js/checkPermission.js?v=<?= $checkPermissionVersion ?>"></script>
</head>

<body>
	<?php include("components/modal_rights_options.php"); ?>
	<?php include("components/modal_extra_services_options.php"); ?>
	<?php include("components/modal_add_right.php"); ?>
	<?php include("components/modal_add_service.php"); ?>
	<?php include("components/message.php"); ?>
	<?php include("components/confirm_and_notification.php"); ?>
	<?php include("components/header.php"); ?>
	<?php include("components/system_container.php"); ?>
</body>

</html>