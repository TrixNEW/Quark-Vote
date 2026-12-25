<?php

declare(strict_types=1);

if(ini_get("phar.readonly")){
	fwrite(STDERR, "Run php -d phar.readonly=0 build.php\n");
	exit(1);
}

$directory = __DIR__ . "/build";
if(!is_dir($directory) && !mkdir($directory)){
	throw new RuntimeException("Could not create $directory");
}
$output = "$directory/QuarkVote.phar";
$temp = "$directory/" . bin2hex(random_bytes(8)) . ".phar";
try{
	$phar = new Phar($temp);
	$phar->startBuffering();
	$phar->setStub("<?php __HALT_COMPILER();");
	foreach(["plugin.toml", "resources/config.toml", "LICENSE"] as $file){
		$phar->addFile(__DIR__ . "/$file", $file);
	}
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . "/src/Trix/Vote", FilesystemIterator::SKIP_DOTS));
	$phar->buildFromIterator(new RegexIterator($files, '/\.php$/'), __DIR__);
	$phar->stopBuffering();
	unset($phar);
	if(!rename($temp, $output)){
		throw new RuntimeException("Could not replace $output");
	}
	echo "Built $output\n";
}finally{
	if(is_file($temp)){
		unlink($temp);
	}
}
