<?php
// logout.php — simple redirect logout (fallback)
session_start();
session_destroy();
setcookie('remember_token', '', time()-3600, '/');
setcookie('remember_user',  '', time()-3600, '/');
header('Location: login.html');
exit;
?>
