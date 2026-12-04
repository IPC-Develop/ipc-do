<?php
// IPC Do の入口。画面はすべてこのファイルを通る(?p=ページ名)
define('IPCDO', 1);
require __DIR__ . '/lib/app.php';
app_run();
