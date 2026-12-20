<?php
/**
 * 在线更新：读取当前运行的提交，并触发 bin/update.sh。
 *
 * 更新脚本直接从 GitHub 下载 tar.gz 覆盖文件，不要求当前目录是 Git 仓库。
 * 当前提交优先读取 storage/current_commit，没有时再尝试从 Git 读取。
 *
 * 为什么用 proc_open 而不是 exec/shell_exec：
 *  - 数组形式传参，完全不经过 shell 解析，杜绝命令注入；
 *  - 能拿到退出码、stdout 与 stderr；
 *  - 支持超时终止，避免下载/composer 卡住占满 PHP-FPM 进程。
 */

namespace App\Core;

class Updater
{
    public static function root()
    {
        return dirname(__DIR__, 2);
    }

    /**
     * 当前运行版本信息。
     *
     * @return array{commit:string,full_commit:string,branch:string,subject:string,date:string,can_update:bool,reason:string}
     */
    public static function info()
    {
        $root = self::root();
        $full = self::fullCommit();
        $branch = self::git(['rev-parse', '--abbrev-ref', 'HEAD'], $root);
        if ($branch === '' || $branch === 'HEAD') {
            $branch = 'main';
        }
        $subject = self::git(['log', '-1', '--format=%s'], $root);
        $date = self::git(['log', '-1', '--format=%cI'], $root);
        list($can, $reason) = self::canUpdate();

        return [
            'commit' => $full !== '' ? substr($full, 0, 7) : '',
            'full_commit' => $full,
            'branch' => $branch,
            'subject' => $subject,
            'date' => $date,
            'can_update' => $can,
            'reason' => $reason,
        ];
    }

    /**
     * 是否具备在线更新条件。
     *
     * @return array{0:bool,1:string}
     */
    public static function canUpdate()
    {
        if (!function_exists('proc_open')) {
            return [false, '服务器禁用了 proc_open，无法在线更新；请登录服务器执行：bash bin/update.sh'];
        }
        $root = self::root();
        if (!is_file($root . '/bin/update.sh')) {
            return [false, '找不到 bin/update.sh'];
        }
        $bashTest = self::run([self::bashBinary(), '-c', 'exit 0'], $root, 5);
        if ($bashTest['code'] !== 0) {
            return [false, '服务器未安装 bash，无法执行更新脚本'];
        }
        $tarTest = self::run([self::bashBinary(), '-c', 'command -v tar >/dev/null 2>&1'], $root, 5);
        if ($tarTest['code'] !== 0) {
            return [false, '服务器未安装 tar，无法解压更新包'];
        }
        $netTest = self::run(
            [self::bashBinary(), '-c', 'command -v curl >/dev/null 2>&1 || command -v wget >/dev/null 2>&1'],
            $root,
            5
        );
        if ($netTest['code'] !== 0) {
            return [false, '服务器未安装 curl 或 wget，无法下载更新包'];
        }
        foreach (['', '/src', '/views', '/assets', '/bin', '/migrations', '/storage'] as $sub) {
            $dir = $root . $sub;
            if (is_dir($dir) && !is_writable($dir)) {
                return [false, '项目目录不可写：' . $dir . '；请让 PHP 运行用户对该目录有写权限（例如 chown -R www-data:www-data）'];
            }
        }
        foreach (['/index.php', '/bin/update.sh'] as $file) {
            $path = $root . $file;
            if (is_file($path) && !is_writable($path)) {
                return [false, '项目文件不可写：' . $path . '；请让 PHP 运行用户对该文件有写权限（例如 chown -R www-data:www-data）'];
            }
        }
        return [true, ''];
    }

    /**
     * 执行 bin/update.sh，解析脚本输出的 UPDATE_RESULT 行。
     *
     * @return array{ok:bool,updated:bool,old_commit:string,new_commit:string,message:string,log:string}
     */
    public static function runUpdate()
    {
        list($can, $reason) = self::canUpdate();
        if (!$can) {
            return [
                'ok' => false,
                'updated' => false,
                'old_commit' => self::shortCommit(),
                'new_commit' => self::shortCommit(),
                'message' => $reason,
                'log' => '',
            ];
        }

        $root = self::root();
        $result = self::run([self::bashBinary(), $root . '/bin/update.sh'], $root, 300);
        $combined = trim($result['out'] . ($result['err'] !== '' ? "\n" . $result['err'] : ''));

        $parsed = null;
        foreach (array_reverse(preg_split('/\r?\n/', $combined)) as $line) {
            if (strpos($line, 'UPDATE_RESULT:') === 0) {
                $decoded = json_decode(trim(substr($line, strlen('UPDATE_RESULT:'))), true);
                if (is_array($decoded)) {
                    $parsed = $decoded;
                    break;
                }
            }
        }

        if (is_array($parsed)) {
            $parsed['ok'] = !empty($parsed['ok']);
            $parsed['updated'] = !empty($parsed['updated']);
            $parsed['old_commit'] = (string) ($parsed['old_commit'] ?? '');
            $parsed['new_commit'] = (string) ($parsed['new_commit'] ?? '');
            $parsed['message'] = (string) ($parsed['message'] ?? '');
            $parsed['log'] = $combined;
            return $parsed;
        }

        $message = !empty($result['timed_out'])
            ? '更新超时，请稍后重试或登录服务器执行：bash bin/update.sh'
            : '更新脚本执行失败（退出码 ' . (int) $result['code'] . '）';
        return [
            'ok' => false,
            'updated' => false,
            'old_commit' => self::shortCommit(),
            'new_commit' => self::shortCommit(),
            'message' => $message,
            'log' => $combined,
        ];
    }

    private static function shortCommit()
    {
        $full = self::fullCommit();
        return $full !== '' ? substr($full, 0, 7) : '';
    }

    /**
     * 当前运行的完整提交：优先 storage/current_commit（非 Git 部署更新后写入），
     * 否则尝试从 Git 命令或 .git 目录读取。
     */
    private static function fullCommit()
    {
        $stored = self::readStoredCommit();
        if ($stored !== '') {
            return $stored;
        }
        $root = self::root();
        $full = self::git(['rev-parse', 'HEAD'], $root);
        if ($full === '') {
            // PHP 禁用了 proc_open 或没有 git 时，直接读 .git 文件也能拿到提交号
            $full = self::readHeadFromGitDir($root);
        }
        return preg_match('/^[0-9a-f]{40}$/i', $full) ? $full : '';
    }

    private static function readStoredCommit()
    {
        $file = self::root() . '/storage/current_commit';
        if (!is_file($file)) {
            return '';
        }
        $sha = trim((string) @file_get_contents($file));
        return preg_match('/^[0-9a-f]{40}$/i', $sha) ? $sha : '';
    }

    private static function git(array $args, $cwd)
    {
        $git = self::gitBinary();
        if ($git === null) {
            return '';
        }
        $cmd = array_merge([$git, '-c', 'safe.directory=' . $cwd, '-C', $cwd], $args);
        $result = self::run($cmd, $cwd, 8);
        if ($result['code'] !== 0) {
            return '';
        }
        return trim($result['out']);
    }

    private static function gitBinary()
    {
        static $found = false;
        if ($found !== false) {
            return $found;
        }
        $candidates = [];
        $env = getenv('GIT_BINARY');
        if ($env !== false && $env !== '') {
            $candidates[] = $env;
        }
        $candidates = array_merge($candidates, [
            '/usr/bin/git',
            '/usr/local/bin/git',
            '/bin/git',
            '/opt/homebrew/bin/git',
            'git',
        ]);
        foreach ($candidates as $candidate) {
            if ($candidate !== 'git' && !is_executable($candidate)) {
                continue;
            }
            $result = self::run([$candidate, '--version'], self::root(), 5);
            if ($result['code'] === 0 && stripos($result['out'], 'git version') !== false) {
                return $found = $candidate;
            }
        }
        return $found = null;
    }

    private static function bashBinary()
    {
        foreach (['/bin/bash', '/usr/bin/bash', '/usr/local/bin/bash'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }
        return 'bash';
    }

    /**
     * 不依赖 git 时从 .git 目录读取 HEAD 指向的提交（兼容 worktree 的 gitdir 指针）。
     */
    private static function readHeadFromGitDir($root)
    {
        $gitPath = $root . '/.git';
        if (is_file($gitPath)) {
            $content = (string) @file_get_contents($gitPath);
            if (!preg_match('/^gitdir:\s*(.+)$/m', $content, $m)) {
                return '';
            }
            $dir = trim($m[1]);
            if ($dir !== '' && $dir[0] !== '/') {
                $dir = $root . '/' . $dir;
            }
            $gitDir = $dir;
        } elseif (is_dir($gitPath)) {
            $gitDir = $gitPath;
        } else {
            return '';
        }

        $head = trim((string) @file_get_contents($gitDir . '/HEAD'));
        if ($head === '') {
            return '';
        }
        if (preg_match('/^[0-9a-f]{40}$/i', $head)) {
            return $head;
        }
        if (!preg_match('#^ref:\s*(.+)$#', $head, $m)) {
            return '';
        }
        $ref = trim($m[1]);
        $refFile = $gitDir . '/' . $ref;
        if (is_file($refFile)) {
            $sha = trim((string) @file_get_contents($refFile));
            if (preg_match('/^[0-9a-f]{40}$/i', $sha)) {
                return $sha;
            }
        }
        $packed = (string) @file_get_contents($gitDir . '/packed-refs');
        if ($packed !== '') {
            foreach (explode("\n", $packed) as $line) {
                if (preg_match('/^([0-9a-f]{40})\s+(refs\/\S+)$/i', trim($line), $mm) && $mm[2] === $ref) {
                    return $mm[1];
                }
            }
        }
        return '';
    }

    /**
     * @return array{code:int,out:string,err:string,timed_out:bool}
     */
    private static function run(array $cmd, $cwd, $timeout = 120)
    {
        if (!function_exists('proc_open')) {
            return ['code' => -1, 'out' => '', 'err' => 'proc_open 不可用', 'timed_out' => false];
        }
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $proc = @proc_open($cmd, $descriptors, $pipes, $cwd, null);
        if (!is_resource($proc)) {
            return ['code' => -1, 'out' => '', 'err' => '无法启动子进程', 'timed_out' => false];
        }
        @fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out = '';
        $err = '';
        $timedOut = false;
        $start = microtime(true);

        while (true) {
            $read = [];
            if (!feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (!feof($pipes[2])) {
                $read[] = $pipes[2];
            }
            if (!$read) {
                break;
            }
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 200000);
            if ($ready === false) {
                break;
            }
            if ($ready > 0) {
                foreach ($read as $stream) {
                    $chunk = @fread($stream, 8192);
                    if ($chunk === false || $chunk === '') {
                        continue;
                    }
                    if ($stream === $pipes[1]) {
                        $out .= $chunk;
                    } else {
                        $err .= $chunk;
                    }
                }
            }
            if (microtime(true) - $start > $timeout) {
                $timedOut = true;
                @proc_terminate($proc, 9);
                break;
            }
        }

        $out .= (string) @stream_get_contents($pipes[1]);
        $err .= (string) @stream_get_contents($pipes[2]);
        @fclose($pipes[1]);
        @fclose($pipes[2]);
        $code = @proc_close($proc);

        return ['code' => $code, 'out' => $out, 'err' => $err, 'timed_out' => $timedOut];
    }
}
