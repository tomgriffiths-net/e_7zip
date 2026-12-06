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

        // Windows 7-Zip always has RAR support, Linux builds need a separate package for it.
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

        // Linux: 7z is the normal name. Some builds (the 7zip package on Ubuntu 22.04 / Debian 12) only ship 7zz,
        // and the old p7zip package can ship only 7za.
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
            if(!cmd::which('apt-get')){
                mklog(3, "Automatic 7zip install needs apt (Ubuntu/Debian), please install 7zip with your package manager");
                return false;
            }
            if(!is_admin::check()){
                mklog(1, "Installing 7zip needs root, you may be asked for your sudo password");
            }

            // 7zip is the maintained upstream build (Ubuntu 22.04+ / Debian 12+), p7zip-full is the old fork for older releases.
            if(!(linuxcmd::aptInstall('7zip') || linuxcmd::aptInstall('p7zip-full')) || !self::path()){
                mklog(3, "Failed to install 7zip with apt");
                return false;
            }

            // Not required, a failure here only means .rar files can't be extracted.
            if(!self::supportsRar()){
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
        return self::run('x ' . cmd::arg($archive) . ' -o' . cmd::arg($destDir), "extract $archive");
    }

    /**
     * Creates an archive from a file or folder, the type comes from the extension (.7z, .zip, .tar, ...).
     * A folder is stored with its own name at the top of the archive. If the archive already exists the input is added to it.
     * Never asks questions, returns false if 7zip is not installed.
     *
     * @param string $inPath The file or folder to archive.
     * @param string $outArchive The archive to create.
     * @return boolean Whether the archive was created.
     */
    public static function create(string $inPath, string $outArchive):bool{
        if(!file_exists($inPath)){
            mklog(2, "Cannot archive $inPath: not found");
            return false;
        }
        return self::run('a ' . cmd::arg($outArchive) . ' ' . cmd::arg($inPath), "create $outArchive");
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
     */
    private static function rarSupportPackage():?string{
        if(PHP_OS_FAMILY === 'Windows' || !cmd::which('apt-get') || !($exe = self::path())){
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
            mklog(2, "RAR support for 7zip is not available from apt, enable multiverse (Ubuntu) or non-free (Debian) to get it");
            return false;
        }

        if(!linuxcmd::aptInstall($package) || !self::supportsRar()){
            mklog(2, "Failed to add RAR support to 7zip ($package)");
            return false;
        }

        mklog(1, "Added RAR support to 7zip");
        return true;
    }
}
