<?php

declare(strict_types=1);

use pocketmine\snooze\SleeperHandler;
use quark\command\CommandSender;
use quark\command\SimpleCommandMap;
use quark\event\HandlerListManager;
use quark\event\Listener;
use quark\event\player\PlayerJoinEvent;
use quark\event\player\PlayerQuitEvent;
use quark\lang\KnownTranslationFactory;
use quark\lang\Language;
use quark\lang\Translatable;
use quark\permission\DefaultPermissions;
use quark\permission\Permission;
use quark\permission\PermissionManager;
use quark\player\Player;
use quark\plugin\PluginDescription;
use quark\plugin\PluginManager;
use quark\plugin\ScriptPluginLoader;
use quark\Server;
use quark\thread\ThreadManager;
use quark\thread\ThreadSafeClassLoader;
use quark\utils\MainLogger;
use quark\utils\TextFormat;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Trix\Vote\Main;
use Trix\Vote\PlayerVoteEvent;

require ($argv[1] ?? dirname(__DIR__, 2) . "/Quark") . "/vendor/autoload.php";

ThreadManager::init();
quark\pulse\internal\PulseZones::init();
DefaultPermissions::registerCorePermissions();
$loader = new ThreadSafeClassLoader();
$loader->register();
$root = dirname(__DIR__);
$manifest = new PluginDescription(file_get_contents("$root/plugin.toml"));
$loader->addPath($manifest->getSrcNamespacePrefix(), "$root/src");
foreach($manifest->getPermissions() as $group){
	foreach($group as $permission){
		PermissionManager::getInstance()->addPermission($permission);
	}
}

$server = new class($loader) extends Server{
	public SimpleCommandMap $map;
	public SleeperHandler $sleeper;
	public MainLogger $log;
	public ?Player $online = null;
	public string $reply = "full";
	public int $dispatches = 0;
	public int $announcements = 0;

	public function __construct(private ThreadSafeClassLoader $testLoader){
		$this->map = new SimpleCommandMap();
		$this->sleeper = new SleeperHandler();
		$this->log = new MainLogger(null, false, "test", new DateTimeZone("UTC"));
	}
	public function getPluginCommand(string $name){ return $this->map->getCommand($name); }
	public function getCommandMap() : SimpleCommandMap{ return $this->map; }
	public function getLoader() : ThreadSafeClassLoader{ return $this->testLoader; }
	public function getPluginManager() : PluginManager{ return new PluginManager($this); }
	public function getLanguage() : Language{ return new Language("eng"); }
	public function getLogger() : MainLogger{ return $this->log; }
	public function getTickSleeper() : SleeperHandler{ return $this->sleeper; }
	public function getPlayerByRawUUID(string $rawUUID) : ?Player{ return $this->online; }
	public function broadcastMessage(Translatable|string $message, ?array $recipients = null) : int{
		return ++$this->announcements;
	}
	public function dispatchCommand(CommandSender $sender, string $commandLine, bool $internal = false) : bool{
		++$this->dispatches;
		if($commandLine !== 'give "Player One" diamond 1'){
			throw new RuntimeException("Wrong command");
		}
		if($this->reply === "full"){
			$sender->sendMessage(KnownTranslationFactory::quark_command_give_noSpace("Diamond", "Player One")->prefix(TextFormat::RED));
		}elseif($this->reply === "success" || $this->reply === "partial"){
			$sender->sendMessage(KnownTranslationFactory::commands_give_success("Diamond", "1", "Player One"));
			if($this->reply === "partial"){
				$this->reply = "full";
			}
		}
		return true;
	}
};

$player = new class extends Player{
	public function __construct(){
		$this->spawned = true;
	}
	public function __destruct(){}
	public function getUniqueId() : UuidInterface{ return Uuid::fromString(Uuid::NIL); }
	public function isConnected() : bool{ return true; }
	public bool $signedIn = true;
	public function isAuthenticated() : bool{ return $this->signedIn; }
	public function hasPermission(Permission|string $name) : bool{ return true; }
	public function getName() : string{ return "Player One"; }
	public function sendMessage(Translatable|string $message) : void{}
};
$dir = sys_get_temp_dir() . "/vote-" . bin2hex(random_bytes(8));
mkdir($dir);
$path = $dir . "/" . str_repeat("0", 32);
try{
	$server->online = $player;
	$plugin = new Main(new ScriptPluginLoader(), $server, $manifest, $dir, $dir, $root);
	$plugin->getConfig()->set("key", "test");
	$plugin->onEnableStateChange(true);
	$listener = new class implements Listener{
		/** @var list<Player> */
		public array $votes = [];
		public function onVote(PlayerVoteEvent $event) : void{
			$this->votes[] = $event->getPlayer();
		}
	};
	$server->getPluginManager()->registerEvents($listener, $plugin);
	file_put_contents("$path.ready", "Player One");
	$join = new PlayerJoinEvent($player, "");
	$quit = new PlayerQuitEvent($player, "", "");
	$pool = new ReflectionProperty(Main::class, "pool");
	$wait = static function() use ($plugin, $pool) : void{
		$workers = $pool->getValue($plugin);
		$deadline = microtime(true) + 5;
		while($workers->collectTasks()){
			if(microtime(true) >= $deadline){
				throw new RuntimeException("Payout timed out");
			}
			usleep(1000);
		}
		clearstatcache();
	};
	$player->signedIn = false;
	$join->call();
	$wait();
	if($server->dispatches !== 0){
		throw new RuntimeException("Unauthenticated claim");
	}
	$player->signedIn = true;
	$join->call();
	$server->map->getCommand("vote")->execute($player, "vote", []);
	$wait();
	if($listener->votes !== [] || $server->dispatches !== 1 || $server->announcements !== 0 || !is_file("$path.ready")){
		throw new RuntimeException("Full inventory or duplicate claim mishandled");
	}
	$quit->call();
	$join->call();
	$server->online = null;
	$wait();
	if($listener->votes !== [] || $server->dispatches !== 1 || !is_file("$path.ready")){
		throw new RuntimeException("Offline payout was not deferred");
	}
	$server->online = $player;
	$server->reply = "success";
	$quit->call();
	$join->call();
	$wait();
	if($listener->votes !== [$player] || $server->dispatches !== 2 || $server->announcements !== 1 || is_file("$path.ready")){
		throw new RuntimeException("Deferred reward failed");
	}
	file_put_contents("$path.ready", "Player One");
	$quit->call();
	$join->call();
	$plugin->onEnableStateChange(false);
	clearstatcache();
	if($listener->votes !== [$player] || $server->dispatches !== 2 || !is_file("$path.ready") || is_file("$path.pending")){
		throw new RuntimeException("Shutdown lost or delivered a pending payout");
	}
	HandlerListManager::global()->unregisterAll($plugin);
	$plugin->getConfig()->set("autoclaim", false);
	$plugin->getConfig()->set("vote_announcement", "");
	$plugin->onEnableStateChange(true);
	$server->getPluginManager()->registerEvents($listener, $plugin);
	$join->call();
	$wait();
	if($server->dispatches !== 2){
		throw new RuntimeException("Autoclaim ran while disabled");
	}
	$server->map->getCommand("vote")->execute($player, "vote", []);
	$wait();
	if($listener->votes !== [$player, $player] || $server->dispatches !== 3 || $server->announcements !== 1){
		throw new RuntimeException("Manual vote event depended on the announcement");
	}
	$plugin->onEnableStateChange(false);
	HandlerListManager::global()->unregisterAll($plugin);
	file_put_contents("$path.ready", "Player One");
	$plugin->getConfig()->set("autoclaim", true);
	$plugin->getConfig()->set("vote_announcement", "Voted!");
	$plugin->getConfig()->set("commands", array_fill(0, 2, 'give "{username}" diamond 1'));
	$plugin->onEnableStateChange(true);
	$server->getPluginManager()->registerEvents($listener, $plugin);
	$server->reply = "partial";
	$join->call();
	$wait();
	if($listener->votes !== [$player, $player] || $server->dispatches !== 5 || $server->announcements !== 1 || !is_file("$path.pending") || is_file("$path.ready")){
		throw new RuntimeException("Partial payout was announced or queued for replay");
	}
	$quit->call();
	$join->call();
	$wait();
	if($listener->votes !== [$player, $player] || $server->dispatches !== 5){
		throw new RuntimeException("Partial payout was repeated");
	}
	echo "Plugin integration checks passed\n";
}finally{
	if(isset($plugin) && $plugin->isEnabled()){
		$plugin->onEnableStateChange(false);
	}
	$server->log->shutdownLogWriterThread();
	foreach(glob("$dir/*") as $file){
		unlink($file);
	}
	rmdir($dir);
}
