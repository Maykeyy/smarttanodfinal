<?php
$j = json_decode(file_get_contents('candelaria_geo.json'), true);
foreach($j['features'] as $f) {
    echo $f['properties']['NAME_3'] . PHP_EOL;
}
