<?php
/**
 * Simple Mobile Detect Library
 * Standalone version without dependencies
 * @version 1.0
 */

class Mobile_Detect {
    
    private $userAgent;
    
    // Device regex patterns
    private $devices = [
        // Phones
        'iPhone' => 'iPhone',
        'Android Phone' => 'Android.*Mobile',
        'Windows Phone' => 'Windows Phone',
        'BlackBerry' => 'BlackBerry',
        
        // Tablets
        'iPad' => 'iPad',
        'Android Tablet' => 'Android(?!.*Mobile)',
        'Kindle' => 'Kindle|Silk',
        'Surface' => 'Surface',
    ];
    
    // OS patterns
    private $oses = [
        'iOS' => 'iPhone|iPad|iPod',
        'Android' => 'Android',
        'Windows' => 'Windows',
        'Mac' => 'Macintosh|Mac OS X',
        'Linux' => 'Linux',
        'Chrome OS' => 'CrOS',
    ];
    
    // Browser patterns
    private $browsers = [
        'Chrome' => 'Chrome/[0-9.]+',
        'Firefox' => 'Firefox/[0-9.]+',
        'Safari' => 'Safari/[0-9.]+',
        'Edge' => 'Edge/[0-9.]+|Edg/[0-9.]+',
        'Opera' => 'OPR/[0-9.]+|Opera/[0-9.]+',
        'IE' => 'MSIE [0-9.]+|Trident/[0-9.]+',
    ];
    
    public function __construct($userAgent = null) {
        $this->userAgent = $userAgent ?: ($_SERVER['HTTP_USER_AGENT'] ?? '');
    }
    
    public function setUserAgent($userAgent) {
        $this->userAgent = $userAgent;
        return $this;
    }
    
    // Check if mobile
    public function isMobile() {
        $ua = $this->userAgent;
        return preg_match('/(iPhone|Android.*Mobile|Windows Phone|BlackBerry)/i', $ua);
    }
    
    // Check if tablet
    public function isTablet() {
        $ua = $this->userAgent;
        return preg_match('/(iPad|Android(?!.*Mobile)|Kindle|Silk|Surface)/i', $ua);
    }
    
    // Check specific device
    public function is($device) {
        if (isset($this->devices[$device])) {
            return preg_match('/' . $this->devices[$device] . '/i', $this->userAgent);
        }
        return false;
    }
    
    // Check OS
    public function isOS($os) {
        if (isset($this->oses[$os])) {
            return preg_match('/' . $this->oses[$os] . '/i', $this->userAgent);
        }
        return false;
    }
    
    // Specific device checks
    public function isiPhone() {
        return preg_match('/iPhone/i', $this->userAgent);
    }
    
    public function isiPad() {
        return preg_match('/iPad/i', $this->userAgent);
    }
    
    public function isiOS() {
        return preg_match('/iPhone|iPad|iPod/i', $this->userAgent);
    }
    
    public function isAndroidOS() {
        return preg_match('/Android/i', $this->userAgent);
    }
    
    public function isSamsung() {
        return preg_match('/Samsung/i', $this->userAgent);
    }
    
    public function isGoogle() {
        return preg_match('/Google|Pixel/i', $this->userAgent);
    }
    
    public function isXiaomi() {
        return preg_match('/Xiaomi|Redmi|Mi /i', $this->userAgent);
    }
    
    public function isHuawei() {
        return preg_match('/Huawei|Honor/i', $this->userAgent);
    }
    
    public function isOnePlus() {
        return preg_match('/OnePlus/i', $this->userAgent);
    }
    
    public function isMotorola() {
        return preg_match('/Motorola/i', $this->userAgent);
    }
    
    public function isSony() {
        return preg_match('/Sony|Xperia/i', $this->userAgent);
    }
    
    public function isLG() {
        return preg_match('/LG-/i', $this->userAgent);
    }
    
    public function isAsus() {
        return preg_match('/Asus/i', $this->userAgent);
    }
    
    public function isHTC() {
        return preg_match('/HTC/i', $this->userAgent);
    }
    
    public function isNokia() {
        return preg_match('/Nokia/i', $this->userAgent);
    }
    
    public function isOppo() {
        return preg_match('/Oppo/i', $this->userAgent);
    }
    
    public function isVivo() {
        return preg_match('/Vivo/i', $this->userAgent);
    }
    
    public function isRealme() {
        return preg_match('/Realme/i', $this->userAgent);
    }
    
    // Browser checks
    public function isChrome() {
        return preg_match('/Chrome\//i', $this->userAgent) && !preg_match('/Edg\//i', $this->userAgent);
    }
    
    public function isSafari() {
        return preg_match('/Safari\//i', $this->userAgent) && !preg_match('/Chrome\//i', $this->userAgent);
    }
    
    public function isFirefox() {
        return preg_match('/Firefox\//i', $this->userAgent);
    }
    
    public function isEdge() {
        return preg_match('/Edge\//i', $this->userAgent) || preg_match('/Edg\//i', $this->userAgent);
    }
    
    public function isOpera() {
        return preg_match('/OPR\//i', $this->userAgent) || preg_match('/Opera\//i', $this->userAgent);
    }
    
    public function isIE() {
        return preg_match('/MSIE/i', $this->userAgent) || preg_match('/Trident\//i', $this->userAgent);
    }
    
    public function isUCBrowser() {
        return preg_match('/UCBrowser/i', $this->userAgent);
    }
    
    // Get version
    public function version($type) {
        $patterns = [
            'iOS' => '/iPhone OS (\d+_\d+)/',
            'Android' => '/Android (\d+\.\d+(\.\d+)?)/',
            'Chrome' => '/Chrome\/(\d+\.\d+(\.\d+)?)/',
            'Firefox' => '/Firefox\/(\d+\.\d+(\.\d+)?)/',
            'Safari' => '/Version\/(\d+\.\d+(\.\d+)?)/',
            'Edge' => '/(?:Edge|Edg)\/(\d+\.\d+(\.\d+)?)/',
            'Windows' => '/Windows NT (\d+\.\d+)/',
        ];
        
        if (isset($patterns[$type]) && preg_match($patterns[$type], $this->userAgent, $matches)) {
            return str_replace('_', '.', $matches[1]);
        }
        
        return false;
    }
    
    // Get user agent
    public function getUserAgent() {
        return $this->userAgent;
    }
}