<?php
require("routeros_api.class.php");
$API = new RouterosAPI();
$API->connect(LocalStorage::getInstance()->getValue('mtip'), LocalStorage::getInstance()->getValue('mtuser'), LocalStorage::getInstance()->getValue('mtpass'));
