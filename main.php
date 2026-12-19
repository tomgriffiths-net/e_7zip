<?php
class e_7zip{
    public static function init():void{
        // Questions need someone at a terminal. Unattended runs skip them,
        // and extract(), create() and test() just return false if 7zip is missing.
        if(!sysenv::terminalInfo()['tty']){
            return;
        }

        if(!self::path()){
            echo "A package requires 7zip to be installed, do you want to install it?\n";
            if(user_input::yesNo()){
                self::install();
            }
            return;
        }

        if(!self::isRegistered()){
            if(PHP_OS_FAMILY === 'Windows'){
                echo "A package requires 7zip, it is installed but not on user PATH, would you like to add it?\n";
            }
            else{
                echo "A package requires 7zip, it is installed but there is no 7z command, would you like to create one?\n";
            }
            if(user_input::yesNo()){
                self::register();
            }
        }

        // Windows 7-Zip always has RAR support, Linux builds need a separate package for it (Ubuntu/Debian only, Fedora has none).
        if(PHP_OS_FAMILY !== 'Windows' && !self::supportsRar() && self::rarSupportPackage()){
            echo "7zip is installed without RAR support so it cannot extract .rar files, would you like to add it?\n";
            if(user_input::yesNo()){
                self::installRarSupport();
            }
        }
    }

    /**
     * Finds the 7zip executable.
     *
     * @return string|null The full path to the executable, or null if 7zip is not installed.
     */
    public static function path():?string{
        if(PHP_OS_FAMILY === 'Windows'){
            foreach(['C:\\Program Files\\7-Zip\\7z.exe','C:\\Program Files (x86)\\7-Zip\\7z.exe'] as $path){
                if(is_file($path)){
                    return $path;
                }
            }
            return cmd::which('7z');
        }

        // Linux: 7z is the normal name (Fedora's 7zip package only has 7z). Some builds (the 7zip package on Ubuntu 22.04 / Debian 12)
        // only ship 7zz, and the old p7zip package can ship only 7za.
        foreach(['7z','7zz','7za'] as $name){
            if($found = cmd::which($name)){
                return $found;
            }
        }
        foreach(['/usr/bin/7z','/usr/local/bin/7z','/usr/bin/7zz','/usr/local/bin/7zz','/usr/bin/7za'] as $path){
            if(is_file($path) && is_executable($path)){
                return $path;
            }
        }
        return null;
    }

    /**
     * Checks whether a bare 7z command works.
     *
     * @return boolean Whether 7z is on PATH.
     */
    public static function isRegistered():bool{
        return cmd::which('7z') !== null;
    }

    /**
     * Checks whether 7zip can extract .rar archives.
     *
     * @return boolean Whether the RAR codec is available.
     */
    public static function supportsRar():bool{
        $exe = self::path();
        if(!$exe){
            return false;
        }

        // "7z i" lists codecs, a line ending in "Rar5" means RAR5 (and older RAR) archives can be decompressed.
        exec(cmd::arg($exe) . ' i 2>&1', $out, $code);
        return $code === 0 && preg_match('/\bRar5\s*$/m', implode("\n", $out)) === 1;
    }

    /**
     * Installs 7zip (winget on Windows, apt or dnf on Linux) and makes the 7z command work. Does nothing if it is already installed.
     * On Ubuntu/Debian RAR support is added too if it is available, Fedora's 7zip can't open .rar files.
     *
     * @return boolean Whether 7zip is installed and 7z works.
     */
    public static function install():bool{
        if(self::path()){
            mklog(1, "7zip already installed");
            return self::register();
        }

        if(PHP_OS_FAMILY === 'Windows'){
            exec('winget install --id 7zip.7zip -e --accept-package-agreements --accept-source-agreements', $_, $code);

            if(!self::path()){
                mklog(3, "Failed to install 7zip (winget exit: $code)");
                return false;
            }
        }
        else{
            $manager = linuxcmd::packageManager();
            if($manager === null){
                mklog(3, "Automatic 7zip install needs apt (Ubuntu/Debian) or dnf (Fedora), please install 7zip with your package manager");
                return false;
            }
            if(!is_admin::check()){
                mklog(1, "Installing 7zip needs root, you may be asked for your sudo password");
            }

            // 7zip is the maintained upstream build (Ubuntu 22.04+, Debian 12+, Fedora), p7zip-full / p7zip is the old fork for older releases.
            if(!(linuxcmd::install(['apt' => '7zip', 'dnf' => '7zip']) || linuxcmd::install(['apt' => 'p7zip-full', 'dnf' => 'p7zip'])) || !self::path()){
                mklog(3, "Failed to install 7zip with " . $manager);
                return false;
            }

            // Not required, a failure here only means .rar files can't be extracted.
            if($manager === 'apt' && !self::supportsRar()){
                self::installRarSupport();
            }
        }

        mklog(1, "Installed 7zip");
        return self::register();
    }

    /**
     * Makes the 7z command work, does nothing if it already does.
     *
     * @return boolean Whether 7z is on PATH now.
     */
    public static function register():bool{
        if(self::isRegistered()){
            return true;
        }

        $exe = self::path();
        if(!$exe){
            mklog(3, "Cannot register 7z on PATH: 7zip executable not found");
            return false;
        }

        // On Linux this also covers builds that only ship 7zz or 7za, by linking them as 7z.
        if(!cmd::addToPath($exe, '7z')){
            return false;
        }

        mklog(1, "Registered 7z on PATH");
        return true;
    }

    /**
     * Extracts an archive (7z, zip, tar, gz, rar if supportsRar(), and many more), keeping its folders.
     * Existing files in the destination are overwritten. Never asks questions, returns false if 7zip is not installed.
     *
     * @param string $archive The archive to extract.
     * @param string $destDir The folder to extract into, created if it doesn't exist.
     * @return boolean Whether the archive was extracted.
     */
    public static function extract(string $archive, string $destDir):bool{
        if(!is_file($archive)){
            mklog(2, "Cannot extract $archive: file not found");
            return false;
        }
        return self::run(self::extractArgs($archive, $destDir), "extract $archive");
    }
    /**
     * Gets the command extract() runs, to run it some other way (e.g. in the background with proc_open).
     * Exit codes: 0 ok, 1 warning, 2 or more an error (2 also when the disk is full).
     *
     * @param string $archive The archive to extract.
     * @param string $destDir The folder to extract into, created if it doesn't exist.
     * @return string|null The command, or null if 7zip is not installed.
     */
    public static function extractCmd(string $archive, string $destDir):?string{
        $exe = self::path();
        return $exe ? cmd::arg($exe) . ' ' . self::extractArgs($archive, $destDir) . ' -y -bd' : null;
    }

    /**
     * Creates an archive from a file or folder, the type comes from the extension (.7z, .zip, .tar, ...).
     * A folder is stored with its own name at the top of the archive. If the archive already exists the input is added to it.
     * Never asks questions, returns false if 7zip is not installed.
     *
     * @param string $inPath The file or folder to archive.
     * @param string $outArchive The archive to create.
     * @param integer|null $level Compression level, 0 (store) to 9 (ultra), 7zip's default (5) if null.
     * @return boolean Whether the archive was created.
     */
    public static function create(string $inPath, string $outArchive, ?int $level=null):bool{
        if(!file_exists($inPath)){
            mklog(2, "Cannot archive $inPath: not found");
            return false;
        }
        return self::run(self::createArgs($inPath, $outArchive, $level), "create $outArchive");
    }
    /**
     * Gets the command create() runs, to run it some other way (e.g. in the background with proc_open).
     * Exit codes: 0 ok, 1 warning (e.g. a file couldn't be read), 2 or more an error.
     *
     * @param string $inPath The file or folder to archive, a folder is stored with its own name at the top.
     * @param string $outArchive The archive to create, the type comes from the extension. Added to if it already exists.
     * @param integer|null $level Compression level, 0 (store) to 9 (ultra), 7zip's default (5) if null. 1 and 3 are much faster.
     * @return string|null The command, or null if 7zip is not installed.
     */
    public static function createCmd(string $inPath, string $outArchive, ?int $level=null):?string{
        $exe = self::path();
        return $exe ? cmd::arg($exe) . ' ' . self::createArgs($inPath, $outArchive, $level) . ' -y -bd' : null;
    }

    private static function createArgs(string $inPath, string $outArchive, ?int $level):string{
        return 'a' . ($level !== null ? ' -mx=' . max(0, min(9, $level)) : '') . ' ' . cmd::arg($outArchive) . ' ' . cmd::arg($inPath);
    }
    private static function extractArgs(string $archive, string $destDir):string{
        // x: extract with folders, -o<dir> (no space): where to, -aoa: overwrite all existing files.
        return 'x ' . cmd::arg($archive) . ' -o' . cmd::arg($destDir) . ' -aoa';
    }

    /**
     * Checks an archive's integrity. Never asks questions, returns false if 7zip is not installed.
     *
     * @param string $archive The archive to test.
     * @return boolean Whether the archive is intact.
     */
    public static function test(string $archive):bool{
        if(!is_file($archive)){
            mklog(2, "Cannot test $archive: file not found");
            return false;
        }
        return self::run('t ' . cmd::arg($archive), "test $archive");
    }

    private static function run(string $args, string $action):bool{
        $exe = self::path();
        if(!$exe){
            mklog(2, "Cannot $action: 7zip is not installed");
            return false;
        }

        // -y: yes to all questions, -bd: no progress indicator.
        exec(cmd::arg($exe) . ' ' . $args . ' -y -bd 2>&1', $out, $code);

        // 0 = ok, 1 = warning (e.g. a file was locked), 2+ = real error.
        if($code > 1){
            mklog(3, "7zip failed to $action (exit $code):\n" . implode("\n", array_slice($out, -10)));
            return false;
        }
        if($code === 1){
            mklog(2, "7zip finished $action with warnings:\n" . implode("\n", array_slice($out, -10)));
        }
        return true;
    }

    /**
     * Finds the apt package that adds RAR support to the installed 7zip, if apt has it.
     * Only Ubuntu/Debian have one: Fedora removes RAR support from its 7zip for licence reasons and has no package to add it back.
     */
    private static function rarSupportPackage():?string{
        if(PHP_OS_FAMILY === 'Windows' || linuxcmd::packageManager() !== 'apt' || !($exe = self::path())){
            return null;
        }

        // The 7zip package's RAR codec is the separate 7zip-rar package, the older p7zip's is p7zip-rar.
        // Both are in Ubuntu's multiverse (Debian: non-free).
        exec(cmd::arg($exe) . ' 2>&1', $banner);
        $package = str_contains(implode("\n", $banner), 'p7zip') ? 'p7zip-rar' : '7zip-rar';

        exec('apt-cache show ' . cmd::arg($package) . ' > /dev/null 2>&1', $_, $code);
        return $code === 0 ? $package : null;
    }

    private static function installRarSupport():bool{
        $package = self::rarSupportPackage();
        if(!$package){
            mklog(2, linuxcmd::packageManager() === 'apt'
                ? "RAR support for 7zip is not available from apt, enable multiverse (Ubuntu) or non-free (Debian) to get it"
                : "This system's 7zip can't open .rar files and there is no package to add it, use e_rar for .rar files");
            return false;
        }

        if(!linuxcmd::install(['apt' => $package]) || !self::supportsRar()){
            mklog(2, "Failed to add RAR support to 7zip ($package)");
            return false;
        }

        mklog(1, "Added RAR support to 7zip");
        return true;
    }
}
