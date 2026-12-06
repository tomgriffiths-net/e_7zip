<?php
class e_7zip{
    public static function init():void{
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
}
