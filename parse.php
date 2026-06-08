<?php

require_once (dirname(__FILE__) . '/geotag.php');

$basedir = dirname(__FILE__) . '/cache';


$geo = new stdclass;
$geo->type = 'FeatureCollection';
$geo->features = [];

$files1 = scandir($basedir);

//$files1 = array('MemoirsMuseumVi61Muse');

foreach ($files1 as $directory)
{
	//echo $directory . "\n";
	if (preg_match('/^[\d|\w]/i', $directory))
	{	
		echo $directory . "\n";
		
		$files2 = scandir($basedir . '/' . $directory);

		foreach ($files2 as $filename)
		{
			if (preg_match('/\.txt$/', $filename))
			{	
				$text = file_get_contents($basedir . '/' . $directory . '/' . $filename);
				
				//echo $text . "\n";
				
				$annotations = tag_geo($text);
				
				//print_r($annotations);
				
				foreach ($annotations as $anno)
				{
					if (isset($anno->geojson))
					{
						$geo->features[] = $anno->geojson;
					}
				}
			}
		}
	}
}

file_put_contents('geo.json', json_encode($geo));

?>

				
