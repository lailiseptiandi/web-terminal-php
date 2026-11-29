<?php
declare(strict_types=1);
/* Browser command console with persistent cwd. Keep behind HTTPS and additional access controls. */
if (PHP_SAPI === 'cli-server') {
    $path = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
    if (!in_array($path, ['/', '/index.php', '/terminal.php'], true)) { http_response_code(404); exit('Not found'); }
}

$envFile = getenv('TERMINAL_ENV_FILE');
$envFile = $envFile === false ? __DIR__.'/.env' : $envFile;
$settings = [];
if (is_file($envFile)) {
    $settings = @parse_ini_file($envFile, false, INI_SCANNER_RAW);
    if (!is_array($settings)) { http_response_code(503); exit('Invalid terminal environment file.'); }
}
$config = static function (string $key, string $default = '') use ($settings): string {
    $value = getenv($key);
    if ($value !== false) return $value;
    $value = $settings[$key] ?? null;
    if (!is_string($value)) return $default;
    // INI_SCANNER_RAW removes double quotes but preserves single quotes.
    return strlen($value)>=2 && $value[0]==="'" && str_ends_with($value,"'") ? substr($value,1,-1) : $value;
};
define('USERNAME', $config('TERMINAL_USERNAME'));
define('PASSWORD_HASH', $config('TERMINAL_PASSWORD_HASH'));
define('SHELL_MODE', $config('TERMINAL_SHELL_MODE') === '1');
define('ALLOWED_IPS', array_filter(array_map('trim', explode(',', $config('TERMINAL_ALLOWED_IPS')))));
const MAX_OUTPUT = 50000;
const MAX_SECONDS = 120;
const MAX_EDIT_SIZE = 1048576;

if (ALLOWED_IPS && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ALLOWED_IPS, true)) { http_response_code(403); exit('Forbidden'); }
$rootPath = $config('TERMINAL_WORKSPACE_ROOT', __DIR__);
$root = $rootPath!=='' ? realpath($rootPath) : false;
$startPath = $config('TERMINAL_START_DIRECTORY', $root ?: __DIR__);
$startDir = $startPath!=='' ? realpath($startPath) : false;
$configErrors = [];
if (USERNAME==='') $configErrors[] = 'Set TERMINAL_USERNAME.';
if (!password_get_info(PASSWORD_HASH)['algo']) $configErrors[] = 'Set TERMINAL_PASSWORD_HASH to a valid PHP password_hash() result.';
if (!$root || !is_dir($root)) $configErrors[] = 'Set TERMINAL_WORKSPACE_ROOT to an existing directory.';
elseif (!$startDir || !is_dir($startDir) || !inside($startDir,$root)) $configErrors[] = 'Set TERMINAL_START_DIRECTORY to an existing directory inside TERMINAL_WORKSPACE_ROOT.';
if ($configErrors) {
    $details = implode(' ', $configErrors);
    error_log('Web terminal configuration: '.$details);
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit(PHP_SAPI==='cli-server' ? $details : 'Terminal configuration error. Check the PHP error log.');
}
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ini_set('session.cookie_secure', '1');
session_start();
header('X-Frame-Options: DENY'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: no-referrer'); header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; form-action 'self'; base-uri 'none'");
$_SESSION['csrf'] ??= bin2hex(random_bytes(24));
function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function inside(string $path, string $root): bool { return $path === $root || str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR); }
function currentDir(string $root, string $startDir): string { $d = realpath((string)($_SESSION['cwd'] ?? $startDir)); return $d && is_dir($d) && inside($d, $root) ? $d : $startDir; }
function relDir(string $dir, string $root): string { return $dir === $root ? '~' : '~' . substr($dir, strlen($root)); }
function validCsrf(): bool { return hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? '')); }
function jsonResponse(array $data, int $status=200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    exit;
}
function commandArguments(string $input): array {
    if ($input==='') return [];
    $arguments=[];
    $word=''; $quote=null; $active=false;
    for ($i=0, $length=strlen($input); $i<$length; $i++) {
        $char=$input[$i];
        if ($quote===null && ctype_space($char)) {
            if ($active) $arguments[]=$word;
            $word=''; $active=false;
            continue;
        }
        $active=true;
        if ($char==='\\' && ($quote===null || ($quote==='"' && isset($input[$i+1]) && str_contains('"\\$`', $input[$i+1])))) {
            if (!isset($input[++$i])) return [];
            $word.=$input[$i];
        } elseif ($quote===$char) $quote=null;
        elseif ($quote===null && ($char==='"' || $char==="'")) $quote=$char;
        else $word.=$char;
    }
    if ($quote!==null) return [];
    if ($active) $arguments[]=$word;
    return $arguments;
}
function workspaceFile(string $input, string $cwd, string $root, string $startDir): array {
    $input=trim($input);
    if ($input==='' || $input==='.' || $input==='..' || $input==='~') return [null,'nano: nama file tidak valid'];
    if (str_starts_with($input,'~/')) $path=$startDir.'/'.substr($input,2);
    elseif (str_starts_with($input,'/')) $path=$input;
    else $path=$cwd.'/'.$input;
    $parent=realpath(dirname($path));
    if (!$parent || !is_dir($parent) || !inside($parent,$root)) return [null,'nano: folder di luar workspace atau tidak ditemukan'];
    $path=$parent.DIRECTORY_SEPARATOR.basename($path);
    if (is_link($path)) return [null,'nano: symbolic link tidak boleh diedit'];
    if (file_exists($path) && !is_file($path)) return [null,'nano: target bukan file'];
    if (is_file($path) && filesize($path)>MAX_EDIT_SIZE) return [null,'nano: ukuran file melebihi 1 MB'];
    return [$path,null];
}
function fetchRemote(string $url): string|false {
    if (function_exists('curl_init')) {
        $handle=curl_init($url);
        curl_setopt_array($handle,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>60,CURLOPT_USERAGENT=>'UniversalWebTerminal/2']);
        $data=curl_exec($handle);
        $status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        return is_string($data) && $status>=200 && $status<300 ? $data : false;
    }
    $context=stream_context_create(['http'=>['timeout'=>60,'user_agent'=>'UniversalWebTerminal/2'],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
    return @file_get_contents($url,false,$context);
}
function downloadRemote(string $url, string $destination): bool {
    $file=@fopen($destination,'wb');
    if (!$file) return false;
    if (function_exists('curl_init')) {
        $handle=curl_init($url);
        curl_setopt_array($handle,[CURLOPT_FILE=>$file,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_CONNECTTIMEOUT=>20,CURLOPT_TIMEOUT=>300,CURLOPT_USERAGENT=>'UniversalWebTerminal/2']);
        $ok=curl_exec($handle)===true && (int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE)>=200 && (int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE)<300;
        curl_close($handle);
    } else {
        $source=@fopen($url,'rb',false,stream_context_create(['http'=>['timeout'=>300,'user_agent'=>'UniversalWebTerminal/2'],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]));
        $ok=is_resource($source) && stream_copy_to_stream($source,$file)!==false;
        if (is_resource($source)) fclose($source);
    }
    fclose($file);
    if (!$ok) @unlink($destination);
    return $ok;
}
function portableNodeBin(): ?string {
    $candidates=[];
    foreach (glob(__DIR__.'/node-v*-linux-*/bin/node') ?: [] as $node) if (is_file($node) && is_executable($node)) $candidates[]=$node;
    rsort($candidates,SORT_NATURAL);
    return $candidates[0] ?? null;
}
function installPortableNode(): string {
    if (PHP_OS_FAMILY!=='Linux') return 'Node portable installer hanya dijalankan di server Linux tujuan.';
    if (!is_writable(__DIR__)) return 'Node portable gagal: folder terminal tidak dapat ditulis oleh web server.';
    @set_time_limit(360);
    $machine=strtolower(php_uname('m'));
    $arch=match($machine) {'x86_64','amd64'=>'x64','aarch64','arm64'=>'arm64',default=>null};
    if (!$arch) return "Node portable gagal: arsitektur {$machine} belum didukung.";
    $checksums=fetchRemote('https://nodejs.org/download/release/latest-krypton/SHASUMS256.txt');
    if (!is_string($checksums) || !preg_match('/^([a-f0-9]{64})\s+(node-v([0-9.]+)-linux-'.$arch.'\.tar\.gz)$/m',$checksums,$match)) return 'Node portable gagal: metadata Node 24 LTS tidak dapat diunduh.';
    $expected=$match[1]; $filename=$match[2]; $version=$match[3];
    $archive=tempnam(sys_get_temp_dir(),'uwt-node-');
    if ($archive===false) return 'Node portable gagal: file sementara tidak dapat dibuat.';
    if (!downloadRemote('https://nodejs.org/download/release/latest-krypton/'.$filename,$archive)) return 'Node portable gagal: arsip tidak dapat diunduh. Periksa akses HTTPS keluar hosting.';
    if (!hash_equals($expected,hash_file('sha256',$archive))) { @unlink($archive); return 'Node portable gagal: checksum arsip tidak cocok.'; }
    $result=runCommand(['tar','-xzf',$archive,'-C',__DIR__],__DIR__);
    @unlink($archive);
    $node=__DIR__.DIRECTORY_SEPARATOR."node-v{$version}-linux-{$arch}".DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'node';
    if (!is_file($node)) return "Node portable gagal diekstrak.\n\n{$result}";
    @chmod($node,0755);
    return "Node.js {$version} portable siap.\nLokasi: {$node}\n\n{$result}";
}
function installPortableComposer(): string {
    if (!is_writable(__DIR__)) return 'Composer portable gagal: folder terminal tidak dapat ditulis oleh web server.';
    $signature=fetchRemote('https://composer.github.io/installer.sig');
    $installer=fetchRemote('https://getcomposer.org/installer');
    if (!is_string($signature) || !is_string($installer)) return 'Composer portable gagal: tidak dapat mengunduh installer. Periksa koneksi keluar HTTPS/cURL hosting.';
    if (!hash_equals(trim($signature),hash('sha384',$installer))) return 'Composer portable gagal: checksum installer tidak cocok.';
    $setup=__DIR__.'/.composer-setup-'.bin2hex(random_bytes(6)).'.php';
    if (file_put_contents($setup,$installer,LOCK_EX)===false) return 'Composer portable gagal: installer tidak dapat disimpan.';
    $result=runCommand(['php',$setup,'--install-dir='.__DIR__,'--filename=composer.phar','--2'],__DIR__);
    @unlink($setup);
    return is_file(__DIR__.'/composer.phar') ? "Composer portable siap: ".__DIR__."/composer.phar\n\n".$result : $result;
}
function executablePath(string $binary): ?string {
    $directories=array_filter(explode(PATH_SEPARATOR, (string)getenv('PATH')));
    $directories=array_merge($directories, ['/usr/local/bin','/usr/bin','/bin','/opt/cpanel/composer/bin']);
    if ($binary==='php') {
        $altPhp=glob('/opt/alt/php*/usr/bin/php') ?: [];
        rsort($altPhp, SORT_NATURAL);
        foreach ($altPhp as $path) if (@is_file($path) && @is_executable($path)) return $path;
    }
    foreach (array_unique($directories) as $directory) {
        $path=rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$binary;
        if (@is_file($path) && @is_executable($path)) return $path;
    }
    return null;
}
function runCommand(array $argv, string $cwd, ?callable $onChunk=null, ?callable $onHeartbeat=null): string {
    if (!function_exists('proc_open')) return 'proc_open is disabled by the hosting provider.';
    $requestedBinary=(string)$argv[0];
    $binary=executablePath($requestedBinary);
    $portableNode=portableNodeBin();
    $portableNodeBin=$portableNode ? dirname($portableNode) : null;
    $usingPortableNode=false;
    $portableComposer=is_file($cwd.'/composer.phar') ? $cwd.'/composer.phar' : (is_file(__DIR__.'/composer.phar') ? __DIR__.'/composer.phar' : null);
    if (!$binary && $requestedBinary==='composer' && $portableComposer) {
        $php=executablePath('php');
        if ($php) {
            array_shift($argv);
            $argv=array_merge([$php,$portableComposer],$argv);
            $binary=$php;
        }
    } elseif (!$binary && $portableNodeBin && in_array($requestedBinary,['node','npm','npx'],true)) {
        $candidate=$portableNodeBin.DIRECTORY_SEPARATOR.$requestedBinary;
        if (is_file($candidate) && is_executable($candidate)) {
            $argv[0]=$candidate;
            $binary=$candidate;
            $usingPortableNode=true;
        }
    } elseif ($binary) {
        $argv[0]=$binary;
        if ($requestedBinary==='php' && ($argv[1]??'')!=='-v') {
            array_splice($argv,1,0,['-d','display_errors=0','-d','log_errors=1','-d','error_log=','-d','error_reporting=-1','-d','output_buffering=0','-d','implicit_flush=1']);
        }
    }
    if (!$binary) {
        return "Binary '{$requestedBinary}' tidak ditemukan atau tidak dapat dieksekusi oleh user web server.\nPATH: ".((string)getenv('PATH') ?: '(kosong)')."\nHubungi hosting untuk mengaktifkan {$requestedBinary} CLI, atau untuk Composer unggah composer.phar ke folder project.";
    }
    $environment=getenv();
    foreach (array_keys($environment) as $name) if (str_starts_with($name,'TERMINAL_')) unset($environment[$name]);
    unset($environment['BASH_ENV'], $environment['ENV']);
    if ($requestedBinary==='composer') {
        $composerHome=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'universal-web-terminal-composer-'.substr(hash('sha256',__DIR__),0,12);
        if (!is_dir($composerHome) && !@mkdir($composerHome,0700,true) && !is_dir($composerHome)) {
            return "Composer gagal: COMPOSER_HOME tidak dapat dibuat di {$composerHome}.";
        }
        @chmod($composerHome,0700);
        $environment['COMPOSER_HOME']=$composerHome;
        $environment['COMPOSER_CACHE_DIR']=$composerHome.DIRECTORY_SEPARATOR.'cache';
    }
    if ($usingPortableNode) {
        $environment['PATH']=$portableNodeBin.PATH_SEPARATOR.(string)($environment['PATH']??getenv('PATH')?:'/usr/local/bin:/usr/bin:/bin');
        $npmCache=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'universal-web-terminal-npm-'.substr(hash('sha256',__DIR__),0,12);
        if (!is_dir($npmCache)) @mkdir($npmCache,0700,true);
        $environment['NPM_CONFIG_CACHE']=$npmCache;
    }
    $setsid=PHP_OS_FAMILY==='Linux' && function_exists('posix_kill') ? executablePath('setsid') : null;
    if ($setsid) array_unshift($argv,$setsid);
    $pipes = [];
    $proc = @proc_open($argv, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $cwd, $environment, ['bypass_shell'=>true]);
    if (!is_resource($proc)) return "Gagal menjalankan proses: {$binary}\nKemungkinan proc_open atau eksekusi proses CLI dibatasi oleh hosting.";
    fclose($pipes[0]); stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
    $out=''; $bytes=0; $start=hrtime(true); $lastPulse=$start; $reason=null; $exitCode=null;
    $initial=proc_get_status($proc);
    $pid=$initial['pid'];
    if (!$initial['running']) $exitCode=$initial['signaled'] ? 128+$initial['termsig'] : $initial['exitcode'];
    $readers=[$pipes[1],$pipes[2]];
    $writeChunk=function(string $chunk) use (&$out,&$bytes,$onChunk): void {
        $chunk=substr($chunk,0,MAX_OUTPUT-$bytes);
        if ($chunk==='') return;
        $bytes+=strlen($chunk);
        if ($onChunk) $onChunk($chunk); else $out.=$chunk;
    };
    while (true) {
        $read=$readers; $write=null; $except=null;
        if (!$read) usleep(100000);
        elseif (@stream_select($read,$write,$except,0,100000)>0) {
            foreach ($read as $index=>$stream) {
                $chunk=fread($stream,8192);
                if ($chunk!==false) $writeChunk($chunk);
                if (feof($stream)) unset($readers[$index]);
            }
        }
        if ($exitCode===null) {
            $status=proc_get_status($proc);
            if (!$status['running']) $exitCode=$status['signaled'] ? 128+$status['termsig'] : $status['exitcode'];
        }
        $now=hrtime(true);
        if ($onHeartbeat && $now-$lastPulse>=1000000000) { $onHeartbeat(); $lastPulse=$now; }
        if (connection_aborted() && $onChunk) $reason='koneksi terputus';
        elseif ($now-$start>=MAX_SECONDS*1000000000) $reason='timeout';
        elseif ($bytes>=MAX_OUTPUT) $reason='batas output';
        if ($reason!==null || ($exitCode!==null && !$readers)) break;
    }
    if ($reason!==null) {
        if ($setsid) @posix_kill(-$pid,9);
        if ($exitCode===null) @proc_terminate($proc,9);
    }
    fclose($pipes[1]); fclose($pipes[2]);
    $closeCode=proc_close($proc);
    if ($exitCode===null || $exitCode<0) $exitCode=$closeCode;
    if ($onChunk) {
        $onChunk($reason!==null ? "\n[Dihentikan: {$reason}]\n" : "\n[Exit code: {$exitCode}]\n");
        return '';
    }
    $out=trim(substr($out,0,MAX_OUTPUT));
    if ($reason!==null) return ($out!=='' ? $out."\n" : '')."[Dihentikan: {$reason}]";
    if ($out==='') $out=$exitCode===0 ? 'Command selesai tanpa output.' : 'Command gagal tanpa output error.';
    return $out."\n\n[Exit code: {$exitCode} | Binary: {$binary}]";
}
function streamingCommand(string $line, string $cwd, string $root): ?array {
    if (SHELL_MODE) return ['bash',__DIR__.'/skill.sh','run',$line];
    $exact=[
        'ls'=>['ls','-lah'],'ls -lah'=>['ls','-lah'],'ls -la'=>['ls','-la'],
        'git status'=>['git','status','--short','--branch'],'git pull'=>['git','pull','--ff-only','--no-edit'],
        'git fetch'=>['git','fetch','--prune'],'git branch'=>['git','branch','--show-current'],
        'git log'=>['git','log','-10','--oneline','--decorate'],'git diff'=>['git','diff','--stat'],
        'php -v'=>['php','-v'],'composer --version'=>['composer','--version'],
        'composer install'=>['composer','install','--no-interaction'],'composer dump-autoload'=>['composer','dump-autoload','--no-interaction'],
        'node --version'=>['node','--version'],'npm --version'=>['npm','--version'],
        'npm install'=>['npm','install'],'npm run build'=>['npm','run','build'],
        'php artisan migrate'=>['php','artisan','migrate','--force','--no-interaction','--no-ansi'],
    ];
    if (isset($exact[$line])) return $exact[$line];
    if ($line==='git') return ['git','help','-a'];
    if (preg_match('/^git\s+(.+)$/',$line,$match)) return array_merge(['git'],commandArguments($match[1]));
    if ($line==='php artisan') return ['php','artisan','list','--no-ansi'];
    if (preg_match('/^php artisan\s+(.+)$/',$line,$match)) return array_merge(['php','artisan'],commandArguments($match[1]));
    if ($line==='composer') return ['composer','--version'];
    if (preg_match('/^composer\s+(.+)$/',$line,$match) && $line!=='composer portable-install') return array_merge(['composer'],commandArguments($match[1]));
    if (preg_match('/^php\s+(?:\.\/)?composer\.phar(?:\s+(.*))?$/',$line,$match)) return array_merge(['composer'],isset($match[1]) && $match[1]!=='' ? commandArguments($match[1]) : ['--version']);
    $args=commandArguments($line);
    if (($args[0]??null)==='php' && isset($args[1]) && !str_starts_with($args[1],'-')) {
        $script=realpath(str_starts_with($args[1],'/') ? $args[1] : $cwd.'/'.$args[1]);
        if ($script && inside($script,$root) && is_file($script) && strtolower(pathinfo($script,PATHINFO_EXTENSION))==='php') {
            return array_merge(['php','-f',$script,'--'],array_slice($args,2));
        }
    }
    return null;
}
$msg = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !validCsrf()) { http_response_code(403); exit('Invalid CSRF token'); }
if (isset($_POST['logout'])) { $_SESSION=[]; session_destroy(); header('Location: '.strtok($_SERVER['REQUEST_URI'],'?')); exit; }
if (isset($_POST['login'])) {
    $attempts=(int)($_SESSION['attempts']??0);
    if ($attempts >= 5) $msg='Too many attempts in this session.';
    elseif (hash_equals(USERNAME,(string)($_POST['username']??'')) && password_verify((string)($_POST['password']??''),PASSWORD_HASH)) {
        session_regenerate_id(true); $_SESSION['auth']=true; $_SESSION['attempts']=0; $_SESSION['csrf']=bin2hex(random_bytes(24)); $_SESSION['cwd']=$startDir;
    } else { $_SESSION['attempts']=$attempts+1; $msg='Invalid credentials.'; }
}
$auth=($_SESSION['auth']??false)===true;
$editorPath=null;
$editorContent='';
if ($auth && isset($_POST['save_editor'])) {
    $cwd=currentDir($root,$startDir);
    [$path,$error]=workspaceFile((string)($_POST['editor_path']??''),$cwd,$root,$startDir);
    $content=(string)($_POST['editor_content']??'');
    if ($error) $msg=$error;
    elseif (strlen($content)>MAX_EDIT_SIZE) $msg='nano: isi file melebihi 1 MB';
    elseif (file_put_contents($path,$content,LOCK_EX)===false) $msg='nano: file gagal disimpan';
    else $msg='[ Wrote '.strlen($content).' bytes to '.$path.' ]';
}
if ($auth && isset($_POST['complete_cd'])) {
    if (!validCsrf()) jsonResponse(['error'=>'Invalid CSRF token'], 403);
    $cwd=currentDir($root,$startDir);
    $typed=(string)$_POST['complete_cd'];
    $slash=strrpos($typed, '/');
    $prefix=$slash===false ? '' : substr($typed, 0, $slash+1);
    $needle=$slash===false ? $typed : substr($typed, $slash+1);
    if ($prefix==='~/') $parent=$startDir;
    elseif (str_starts_with($prefix, '~/')) $parent=$startDir.'/'.substr($prefix, 2);
    elseif (str_starts_with($prefix, '/')) $parent=$prefix;
    else $parent=$cwd.'/'.$prefix;
    $resolvedParent=realpath($parent);
    $matches=[];
    if ($resolvedParent && is_dir($resolvedParent) && inside($resolvedParent,$root)) {
        foreach (scandir($resolvedParent) ?: [] as $entry) {
            if ($entry==='.' || $entry==='..' || str_starts_with($entry,'.') || !str_starts_with(strtolower($entry),strtolower($needle))) continue;
            $candidate=$resolvedParent.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($candidate) && !is_link($candidate)) $matches[]=$prefix.$entry.'/';
        }
    }
    natcasesort($matches);
    jsonResponse(['matches'=>array_values($matches)]);
}
if (isset($_POST['stream_command'])) {
    if (!$auth) jsonResponse(['error'=>'Sesi login berakhir.'],401);
    $cwd=currentDir($root,$startDir);
    $line=trim((string)$_POST['stream_command']);
    $argv=$line!=='' && strlen($line)<=4096 && !str_contains($line,"\0") ? streamingCommand($line,$cwd,$root) : null;
    if (!$argv) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        exit("Perintah tidak tersedia. Ketik help untuk daftar perintah.\n");
    }
    session_write_close();
    @ini_set('zlib.output_compression','0');
    @set_time_limit(MAX_SECONDS+10);
    ignore_user_abort(true);
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Cache-Control: no-store, no-transform');
    header('X-Accel-Buffering: no');
    while (ob_get_level()>0 && @ob_end_flush()) {}
    $emit=static function(string $chunk): void { echo json_encode(['data'=>base64_encode($chunk)])."\n"; flush(); };
    $emit(USERNAME.'@web:'.relDir($cwd,$root).'$ '.$line."\n");
    $streamResult=runCommand($argv,$cwd,$emit,static function(): void { echo "{}\n"; flush(); });
    if ($streamResult!=='') $emit($streamResult."\n");
    exit;
}
if ($auth && isset($_POST['command'])) {
    $cwd=currentDir($root,$startDir);
    $line=trim((string)$_POST['command']);
    if (strlen($line)>4096 || str_contains($line,"\0")) $msg='Perintah tidak valid atau terlalu panjang.';
    elseif ($line==='') $msg='';
    elseif ($line==='clear') $msg='__CLEAR__';
    elseif ($line==='pwd') $msg=$cwd;
    elseif (preg_match('/^nano(?:\s+(.+))?$/s',$line,$nanoMatch)) {
        $args=commandArguments((string)($nanoMatch[1]??''));
        if (count($args)!==1) $msg='Pemakaian: nano [file]';
        else {
            [$editorPath,$error]=workspaceFile($args[0],$cwd,$root,$startDir);
            if ($error) $msg=$error;
            else $editorContent=is_file($editorPath) ? (string)file_get_contents($editorPath) : '';
        }
    }
    elseif ($line==='cd' || preg_match('/^cd\s+(.+)$/s',$line,$matches)) {
        $args=commandArguments($matches[1]??'');
        $target=$line==='cd' ? $startDir : ($args[0]??'');
        if ($target==='~' || $target==='~/') $target=$startDir;
        elseif (str_starts_with($target,'~/')) $target=$startDir.'/'.substr($target,2);
        elseif (!str_starts_with($target,'/')) $target=$cwd.'/'.$target;
        $resolved=realpath($target);
        if ($line!=='cd' && (count($args)!==1 || $args[0]==='')) $msg='Pemakaian: cd [folder]';
        elseif (!$resolved || !is_dir($resolved)) $msg='cd: directory not found';
        elseif (!inside($resolved,$root)) $msg='cd: outside allowed project root';
        else $_SESSION['cwd']=$resolved;
    } else {
        if ($line==='node portable-install') {
            $msg=installPortableNode();
        } elseif ($line==='composer portable-install') {
            $msg=installPortableComposer();
        } elseif (preg_match('/^rm\s+-rf\s+(.+)$/', $line, $rmMatch)) {
            $targets=commandArguments($rmMatch[1]);
            $safeTargets=[];
            $error='';
            if (!$targets) $error='rm: target wajib diisi';
            foreach ($targets as $target) {
                $target=rtrim($target, '/');
                if ($target==='' || $target==='~' || in_array(basename($target),['.','..'],true)) { $error='rm: target workspace/root tidak boleh dihapus'; break; }
                if (str_starts_with($target,'~/')) $path=$startDir.'/'.substr($target,2);
                elseif (str_starts_with($target,'/')) $path=$target;
                else $path=$cwd.'/'.$target;
                $parent=realpath(dirname($path));
                if (!$parent || !inside($parent,$root)) { $error="rm: target di luar workspace tidak diizinkan: {$target}"; break; }
                $safePath=$parent.DIRECTORY_SEPARATOR.basename($path);
                if ($safePath===$root || $safePath===$startDir) { $error='rm: target workspace/root tidak boleh dihapus'; break; }
                $safeTargets[]=$safePath;
            }
            $msg=$error!=='' ? $error : runCommand(array_merge(['rm','-rf','--'],$safeTargets),$cwd);
        } elseif ($line==='help') {
            $msg="Navigasi: cd [folder], pwd, clear\nFile: nano [file], rm -rf [path]\nCLI: ls, php migrate.php, php artisan ..., composer ..., git ..., npm install, npm run build\nSetup: composer portable-install, node portable-install";
            if (SHELL_MODE) $msg.="\nMode Bash: mendukung pipe, redirect, dan &&. Sesi proses baru untuk tiap perintah.";
        } elseif ($argv=streamingCommand($line,$cwd,$root)) {
            $msg=runCommand($argv,$cwd);
        } else {
            $msg='Perintah tidak tersedia. Ketik help untuk daftar perintah.';
        }
    }
}
$cwd=currentDir($root,$startDir);
?>
<!doctype html>
<html lang="id">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Project Terminal</title>
<style>
:root{color-scheme:dark;--bg:#050706;--panel:#0b0f0c;--line:#253229;--green:#8ff0a4;--muted:#78877d;--amber:#f9c859}
*{box-sizing:border-box}body{margin:0;min-height:100vh;background:radial-gradient(circle at 50% -20%,#193220 0,#080b09 42%,#030504 100%);color:#dce8df;font:14px ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;padding:clamp(12px,3vw,36px)}
.terminal{max-width:1100px;min-height:620px;margin:auto;border:1px solid #34453a;border-radius:10px;overflow:hidden;background:rgba(5,8,6,.96);box-shadow:0 26px 80px #000b,0 0 0 1px #000}
.titlebar{height:42px;display:flex;align-items:center;justify-content:space-between;padding:0 14px;background:linear-gradient(#252b27,#171c19);border-bottom:1px solid #020302}.dots{display:flex;gap:8px}.dot{width:12px;height:12px;border-radius:50%}.red{background:#ff5f57}.yellow{background:#febc2e}.green{background:#28c840}.title{font-size:12px;color:#c6d0c9}.status{color:var(--green);font-size:11px}
.screen{padding:22px;min-height:575px}.boot{color:var(--muted);margin:0 0 20px;line-height:1.7}.boot strong{color:var(--green);font-weight:500}.muted{color:var(--muted)}
input,button,textarea{font:inherit}.login{max-width:420px}.login input{display:block;width:100%;margin:10px 0;padding:11px 12px;border:1px solid var(--line);border-radius:3px;background:#050805;color:#fff;outline:none}.login input:focus{border-color:var(--green)}
button{border:1px solid #3d5143;border-radius:3px;background:#162119;color:#dce8df;padding:9px 14px;cursor:pointer}button:hover{background:#213027;border-color:#59705f}.command{display:flex;align-items:center;gap:9px;margin-top:16px}.command input{flex:1;min-width:0;border:0;outline:0;background:transparent;color:#fff;padding:8px 0;caret-color:var(--green)}.prompt{color:var(--green);white-space:nowrap}.prompt .host{color:#75bfff}.run{padding:7px 12px;color:var(--green)}
pre{white-space:pre-wrap;overflow-wrap:anywhere;min-height:330px;max-height:60vh;overflow:auto;margin:0;padding:0;color:#d7e0da;background:transparent;line-height:1.55}.hint{margin:16px 0 0;color:#617067;font-size:12px}.hint code{color:var(--amber)}.toolbar{display:flex;justify-content:flex-end;margin-top:18px}.logout{color:#aab5ad;background:transparent}
.editor{position:fixed;inset:0;z-index:10;background:#060806;display:grid;grid-template-rows:38px 1fr 42px;color:#e6eee8}.editor-bar,.editor-help{display:flex;align-items:center;justify-content:space-between;padding:0 14px;background:#e8e8e8;color:#111}.editor textarea{width:100%;height:100%;resize:none;border:0;outline:0;padding:14px;background:#050805;color:#f1f5f2;line-height:1.5;tab-size:4}.editor-help{background:#101a13;color:#dce8df;border-top:1px solid #324236}.editor-help button{padding:5px 12px}.editor-help .save{background:#244c2d;color:#b8ffc6}
.run.running{color:#ff8d87;border-color:#7b3936;background:#321817}
@media(max-width:650px){body{padding:0}.terminal{min-height:100vh;border:0;border-radius:0}.screen{padding:16px}.titlebar .status{display:none}.command{align-items:flex-start;flex-wrap:wrap}.command input{width:calc(100% - 120px)}pre{min-height:55vh}}
</style>
<div class="terminal">
<div class="titlebar"><div class="dots"><span class="dot red"></span><span class="dot yellow"></span><span class="dot green"></span></div><div class="title">web-terminal</div><div class="status"><?=SHELL_MODE?'MODE BASH':'MODE CLI'?></div></div>
<div class="screen">
<p class="boot"><strong>Web Terminal PHP</strong><?php if ($auth): ?><br><span class="muted">workspace: <?=esc($root)?></span><?php endif; ?></p>
<?php if (!$auth): ?>
<form class="login" method="post">
<input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
<input name="username" placeholder="Username" required>
<input name="password" type="password" placeholder="Password" required>
<button name="login" value="1">Login</button>
</form>
<?php else: ?>
<form method="post" class="command">
<input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
<span class="prompt"><span class="host"><?=esc(USERNAME)?>@web</span>:<?=esc(relDir($cwd,$root))?>$</span>
<input id="cmd" name="command" aria-label="Command" autofocus autocomplete="off" spellcheck="false">
<button class="run">enter ↵</button>
</form>
<p class="hint"><code>Tab</code> autocomplete &nbsp; <code>↑↓</code> history &nbsp; <code>nano file</code> editor &nbsp; <code>help</code> commands</p>
<form method="post">
<input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
<div class="toolbar"><button class="logout" name="logout" value="1">logout</button></div>
</form>
<?php endif; ?>
<pre id="output" tabindex="0" aria-label="Output terminal">
<?=esc($msg)?>
</pre>
</div>
</div>
<?php if ($auth && $editorPath!==null): ?>
<form method="post" class="editor">
<input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
<input type="hidden" name="editor_path" value="<?=esc($editorPath)?>">
<div class="editor-bar"><strong>GNU nano (web)</strong><span><?=esc($editorPath)?></span><span>Modified</span></div>
<textarea name="editor_content" autofocus spellcheck="false"><?=esc($editorContent)?></textarea>
<div class="editor-help"><span>Browser editor · maximum 1 MB</span><span><button name="cancel_editor" value="1">^X Cancel</button> <button class="save" name="save_editor" value="1">^O Save</button></span></div>
</form>
<?php endif; ?>
<script>
const field=document.getElementById('cmd');
if(field){
    const shellMode=<?=SHELL_MODE?'true':'false'?>;
    const csrf=field.form.querySelector('[name="csrf"]').value;
    const key='project_terminal_history';
    let history=[];
    let historyIndex=0;
    let tabMatches=[];
    let tabIndex=0;
    let tabSource='';
    let streamController=null;
    try{history=JSON.parse(sessionStorage.getItem(key)||'[]')}catch(e){}
    historyIndex=history.length;
    field.form.addEventListener('submit',async event=>{
        if(streamController){event.preventDefault();streamController.abort();return}
        const value=field.value.trim();
        if(!value){event.preventDefault();return}
        history.push(value);
        history=history.slice(-50);
        historyIndex=history.length;
        try{sessionStorage.setItem(key,JSON.stringify(history))}catch(e){}
        const local=/^(?:cd|nano)(?:\s|$)|^(?:clear|pwd|help|composer portable-install|node portable-install)$|^rm\s+-rf\s+/;
        if(local.test(value) && !(shellMode && /[|&;<>]/.test(value.replace(/\\.|"(?:\\.|[^"\\])*"|'[^']*'/g,''))))return;
        event.preventDefault();
        const output=document.getElementById('output');
        const button=field.form.querySelector('.run');
        streamController=new AbortController();
        button.textContent='stop ■';
        button.classList.add('running');
        field.disabled=true;
        output.textContent='';
        try{
            const body=new URLSearchParams({csrf,stream_command:value});
            const response=await fetch(location.href,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body,signal:streamController.signal});
            if(!response.ok){output.textContent=await response.text();return}
            if(!response.body || !response.headers.get('Content-Type')?.startsWith('application/x-ndjson')) throw new Error('Respons terminal tidak valid.');
            const reader=response.body.getReader();
            const framing=new TextDecoder();
            const decoder=new TextDecoder();
            let pending='';
            while(true){
                const {value:chunk,done}=await reader.read();
                if(done)break;
                pending+=framing.decode(chunk,{stream:true});
                const frames=pending.split('\n');
                pending=frames.pop();
                const follow=output.scrollHeight-output.clientHeight-output.scrollTop<12;
                for(const frame of frames){
                    const {data}=JSON.parse(frame);
                    if(data) output.append(decoder.decode(Uint8Array.from(atob(data),char=>char.charCodeAt(0)),{stream:true}));
                }
                if(follow) output.scrollTop=output.scrollHeight;
            }
            output.append(decoder.decode());
            if(pending) throw new Error('Stream berakhir di tengah respons.');
        }catch(error){
            if(error.name==='AbortError')output.textContent+='\n[Stop dikirim dari browser]\n';
            else output.textContent+='\n[Streaming error: '+error.message+']\n';
        }finally{
            streamController=null;
            button.textContent='enter ↵';
            button.classList.remove('running');
            field.disabled=false;
            field.value='';
            field.focus();
        }
    });
    field.addEventListener('input',()=>{tabSource=''});
    field.addEventListener('keydown',async event=>{
        if(event.key==='ArrowUp'||event.key==='ArrowDown'){
            event.preventDefault();
            historyIndex=Math.max(0,Math.min(history.length,historyIndex+(event.key==='ArrowUp'?-1:1)));
            field.value=history[historyIndex]||'';
            return;
        }
        if(event.key==='Tab'){
            const match=field.value.match(/^cd\s+(.*)$/i);
            if(!match) return;
            event.preventDefault();
            const unescapePath=path=>path.replace(/\\([\s\\'"$`])/g,'$1');
            const source=unescapePath(match[1]);
            const selectedIndex=(tabIndex-1+tabMatches.length)%tabMatches.length;
            const isCurrentSuggestion=tabMatches.length>0 && source===tabMatches[selectedIndex];
            if(tabMatches.length===0 || (!isCurrentSuggestion && source!==tabSource) || (isCurrentSuggestion && tabMatches.length===1)){
                tabSource=source;
                try{
                    const body=new URLSearchParams({csrf,complete_cd:source});
                    const response=await fetch(location.href,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});
                    const data=await response.json();
                    tabMatches=Array.isArray(data.matches)?data.matches:[];
                }catch(e){tabMatches=[]}
                tabIndex=0;
            }
            if(tabMatches.length){
                field.value='cd '+tabMatches[tabIndex%tabMatches.length].replace(/[\s\\'"$`]/g,'\\$&');
                tabIndex++;
                field.setSelectionRange(field.value.length,field.value.length);
            }
        }
    });
}
if(document.getElementById('output')?.textContent.trim()==='__CLEAR__') document.getElementById('output').textContent='';
</script>
</html>
