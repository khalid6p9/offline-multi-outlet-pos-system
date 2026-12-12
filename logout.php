<?php
require_once __DIR__ . '/app/bootstrap.php';
$u=current_user();
if($u) log_activity(!empty($u['company_id'])?(int)$u['company_id']:null,(int)$u['id'],'logout','User logged out.');
session_unset();
session_destroy();
redirect('login.php');
