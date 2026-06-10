<?php

// Find taxon names

$basedir = dirname(__FILE__) . '/cache';

$geo = new stdclass;
$geo->type = 'FeatureCollection';
$geo->features = [];

$files1 = scandir($basedir);

//$files1 = array('MemoirsMuseumVi61Muse');

foreach ($files1 as $directory)
{
	if (preg_match('/^[\d|\w]/i', $directory))
	{	
		echo $directory . "\n";
		
		$files2 = scandir($basedir . '/' . $directory);

		foreach ($files2 as $filename)
		{
			if (preg_match('/\.txt$/', $filename))
			{	
				$base_filename = $basedir . '/' . $directory . '/' . basename($filename, '.txt');
				
				$text_filename = $base_filename . '.txt';
				$json_filename = $base_filename . '.json';
				
				if (!file_exists($json_filename))
				{
					$text = file_get_contents($text_filename);
					
					$command = 'gnfinder -s 1 -w 3 --utf8-input -f pretty ' . $text_filename . ' > ' . $json_filename;
					system($command);
				}

				$json = file_get_contents($json_filename);
				echo $json;
				
			}
		}
	}
}

?>
				
