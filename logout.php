<?php
require_once __DIR__ . '/includes/bootstrap.php';

signOutUser();
setFlash('info', 'You have been signed out.');
redirectTo('login.php');
