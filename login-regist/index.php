<?php
if (isset($_GET['code']) || isset($_GET['page'])) {
    $queryString = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
    header('Location: entry.php' . $queryString);
    exit;
}

header('Location: ../customer/homepage.php');
exit;