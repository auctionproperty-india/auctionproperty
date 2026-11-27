<?php
header('Content-Type: application/xml; charset=utf-8');
$base_url = 'https://primepropertyindia.onrender.com';
?>
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <url><loc><?= $base_url ?>/</loc><priority>1.0</priority></url>
    <url><loc><?= $base_url ?>/login.php</loc><priority>0.8</priority></url>
    <url><loc><?= $base_url ?>/register.php</loc><priority>0.8</priority></url>
    <url><loc><?= $base_url ?>/user_packages.php</loc><priority>0.7</priority></url>
    <url><loc><?= $base_url ?>/apply_ba.php</loc><priority>0.7</priority></url>
</urlset>
