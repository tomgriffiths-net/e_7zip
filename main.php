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
            echo "A package requires 7zip, it is installed but not on user PATH, would you like to add it?\n";
            if(user_input::yesNo()){
                self::register();
            }
        }
    }

    public static function path():?string{
        foreach(['C:\\Program Files\\7-Zip\\7z.exe','C:\\Program Files (x86)\\7-Zip\\7z.exe'] as $path){
            if(is_file($path)){
                return $path;
            }
        }
        return null;
    }
    public static function isRegistered():bool{
        exec('where 7z 2>nul', $_, $code);
        return $code === 0;
    }

    public static function install():bool{
        if(self::path()){
            mklog(1, "7zip already installed");
            if(!self::isRegistered()){
                return self::register();
            }
            return true;
        }

        exec('winget install --id 7zip.7zip -e --accept-package-agreements --accept-source-agreements', $_, $code);

        if(!self::path()){
            mklog(3, "Failed to install 7zip (winget exit: $code)");
            return false;
        }

        return self::register();
    }
    public static function register():bool{
        if(self::isRegistered()){
            mklog(2, "7z already on PATH");
            return true;
        }

        $exe = self::path();
        if(!$exe){
            mklog(3, "Cannot register 7z on PATH: 7z.exe not found");
            return false;
        }
        $dir = dirname($exe);

        // Persist to the USER path (affects future processes / other apps).
        $ps = "[Environment]::SetEnvironmentVariable('Path', ([Environment]::GetEnvironmentVariable('Path','User').TrimEnd(';') + ';$dir'), 'User')";
        exec('powershell -NoProfile -Command ' . escapeshellarg($ps), $_, $psCode);
        if($psCode !== 0){
            mklog(3, "Failed to add 7z dir to user PATH (powershell exit: $psCode)");
            return false;
        }

        // Update THIS process's copy so a bare 7z works immediately for this run + its exec children.
        if(!putenv('PATH=' . getenv('PATH') . ';' . $dir)){
            mklog(2, "Added 7z to user PATH but could not update current php process, please restart PHP-CLI to see changes");
        }

        mklog(1, "Registered 7z on PATH ($dir)");
        return true;
    }
}