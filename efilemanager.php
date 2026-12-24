<?php
/*
    eFilemanager for CouchCMS v2.4
    Author: Enrico Tracanzan
    Github: https://github.com/Nicero/couchCMS-eFilemanager

    FEATURES
        Multiple uploads, multiple downloads (ZIP)    
        Drag&drop of files and subfolders
        Rename, copy, paste, delete of files and folders
        Multiple actions on files
        Create, delete subfolders
        Double-click to access subfolders
        List view, grid view with thumbnails
        Tree view of subfolders
        Right-button contextual menu
        Image preview
        Multilanguage support (language is set automatically according to CouchCMS configuration)        
        Search with autocomplete
        Sort by name, size, date        
        Layout that matches the style of CouchCMS
        Spinning indicator during file operations
        Fully responsive and mobile compatible
        Only two files (plus the languages files). No dependencies
        The code avoids recent PHP syntax on purpose, because Couch also runs on old servers

    INSTALL
        1. Download the ZIP from Github (Code > Download ZIP) and extract it

        2. Create the folder 'efilemanager/' in 'couch/addons/'. You should now have 'couch/addons/efilemanager/' 
        
        3. Extract the content in 'efilemanager.zip' folder into 'couch/addons/efilemanager/'. 
        
        4. If not already renamed rename 'couch/addons/kfunctions.example.php' to 'couch/addons/kfunctions.php'
        
        5. Add to 'couch/addons/kfunctions.php' the following line:
            require_once( K_COUCH_DIR.'addons/efilemanager/efilemanager.php' );
           
        6. Disable KCFinder in 'couch/config.php' setting 'K_USE_KC_FINDER' to '0' in:
            define( 'K_USE_KC_FINDER', 1 );


    TRANSLATIONS
      Copy 'lang/en.php' to 'lang/xx.php' (xx = language code, lowercase) and translate the texts.
      The language is automatically set as the one set for the admin-panel (K_ADMIN_LANG) unless 'language' is set below (see line 94).
      Any missing text is shown in English.
*/

/*
    HOW IT WORKS

    This single file is used in two ways (see the last lines):

      - Loaded by kfunctions.php, on every request handled by Couch: register() connects the add-on
        to the events of Couch, so that the links to KCFinder point to this file instead.
      - Opened by the browser, inside the modal: run() checks the user and then either prints
        the interface (no 'act' in the URL) or executes the action requested by the interface.

    ORDER OF THE CODE

      Settings       what can be changed without knowing the rest
      Integration    links, modal window, CKEditor, on-page editing
      Requests       security checks and choice of the action
      Paths          validation of every name and path sent by the browser
      Thumbnails     previews, and the thumbnails that Couch creates by itself
      Actions        the act_xxx() methods, one for each request of the interface
      Interface      page(): HTML, CSS and JavaScript

    REQUESTS

      efilemanager.php?act=ACTION&type=TYPE&nonce=NONCE&dir=FOLDER

      TYPE is a key of 'extensions' (image, file, flash) and also the name of the folder inside
      the uploads folder of Couch. FOLDER is relative to it and '' is its root.
      All the actions except 'thumb' need POST and answer in JSON (but 'download' sends a file).
      An answer with an 'error' key contains the message to be shown to the user.

    TO ADD AN ACTION

      1. Write an act_xxx() method that returns an array, or throws an Exception with a message.
      2. Call it in the 'switch' of run().
      3. In the JavaScript add an entry to ACTIONS and its icon to ICONS: this creates the button.
         For the right-button menu and the keyboard, add its name in the 'contextmenu' and 'keydown' handlers.
      4. Add the new texts to the files in 'lang/'.
      If it needs a permission, add its name to 'allow' in the settings.

    
*/
class EFileManager{

    // ---- Settings -----------------------------------------------------------------------------
    // These can also be changed without editing this file, from kfunctions.php:
    //   $FUNCS->add_event_listener( 'efilemanager_alter_config', function( &$cfg ){ $cfg['max_width'] = 2000; } );
    static $cfg = array(

        'version'    => '1.1',          // shown in the footer
        'language'   => 'en',           // e.g. 'en', 'it'. Empty: same as K_ADMIN_LANG (in 'couch/config.php')

        // extensions that can be uploaded, for each type of field
        'extensions' => array(
            'image' => 'jpg jpeg png gif webp avif',
            'file'  => '7z aiff asf avi avif bmp csv doc docx flac flv gif gz gzip jpeg jpg m4a m4v mid mov mp3 mp4 mpeg mpg ods odp odt ogg ogv pdf png ppt pptx rar rtf svg tar tgz tif tiff txt vsd wav weba webm webp wma wmv xls xlsx xml zip',
            'flash' => 'swf flv',
        ),

        // what the user can do
        'allow'      => array( 'upload'=>1, 'mkdir'=>1, 'rename'=>1, 'delete'=>1, 'copy'=>1, 'move'=>1, 'download'=>1 ),

        // images (jpg, png, webp) larger than this are scaled down on upload. 0 = no limit
        'max_width'  => 0,
        'max_height' => 0,
        'quality'    => 88,

        'thumb_size' => 260,        // previews, in pixels
        'hidden'     => array( 'file/secure' ),   // folders never shown ('secure' is reserved to 'securefile' regions)
        'dir_perms'  => 0755,
        'file_perms' => 0644,
    );
    // -------------------------------------------------------------------------------------------

    // path of this file, relative to the 'couch' folder
    const URL = 'addons/efilemanager/efilemanager.php';
    const NONCE = 'kc_finder';      // the action used by Couch when it builds the links

    // set while the request is processed: translated texts (English => translation) and language code
    static $labels = array();
    static $lang = 'en';
    // $type:     type of the files being browsed: 'image', 'file' or 'flash'
    // $root:     folder of that type on the disk, e.g. /var/www/site/couch/uploads/image
    // $root_url: the same folder as a URL, with a trailing slash
    // $thumbs:   where the previews are saved, e.g. /var/www/site/couch/uploads/.thumbs/fm/image
    // $thumbs_url: the same folder as a URL, with a trailing slash
    static $type, $root, $root_url, $thumbs, $thumbs_url;

    /* ============================ Integration with the admin-panel ============================ */

    // Connects the add-on to Couch. The events are fired by the core with $FUNCS->dispatch_event():
    // search for that in the source of Couch to see when each one happens and what it receives.
    static function register(){
        global $FUNCS;

        foreach( array('image', 'file') as $type ){
            $FUNCS->add_event_listener( 'alter_render_vars_field_'.$type, array('EFileManager', 'field_vars') );
            $FUNCS->add_event_listener( 'alter_render_output_field_'.$type, array('EFileManager', 'field_output') );
        }
        $FUNCS->add_event_listener( 'ckeditor_alter_config', array('EFileManager', 'ckeditor_config') );
        $FUNCS->add_event_listener( 'add_admin_js', array('EFileManager', 'admin_js') );
        $FUNCS->add_event_listener( 'add_admin_css', array('EFileManager', 'admin_css') );
        $FUNCS->add_event_listener( 'alter_final_page_output', array('EFileManager', 'page_output') );
    }

    // URL that opens the file manager. The nonce proves that the link was created by Couch for the current user.
    static function link( $type ){
        global $FUNCS;
        return K_ADMIN_URL . self::URL . '?nonce=' . $FUNCS->create_nonce( self::NONCE ) . '&type=' . $type;
    }

    // Makes the add-on work also when K_USE_KC_FINDER is 0
    static function field_vars( &$templates, $name, $args ){
        global $CTX, $FUNCS;

        // already set by Couch: nothing to do
        if( $CTX->get('k_field_use_kcfinder') ) return;
        $f = $args[0];
        // values starting with ':' are files in the uploads folder: open the file manager in the same folder
        $dir = '';
        if( is_string($f->data) && substr($f->data, 0, 1)==':' ){
            $pi = $FUNCS->pathinfo( substr($f->data, 1) );
            $dir = urlencode( $f->k_type . '/' . $pi['dirname'] );
        }
        $CTX->set( 'k_field_use_kcfinder', '1' );
        $CTX->set( 'k_field_kcfinder_dir', $dir );
    }

    // The templates of the image/file regions contain the address of KCFinder: replace it with ours
    static function field_output( &$html, $name, $args ){
        $html = str_replace( 'includes/kcfinder/browse.php', self::URL, $html );
    }

    // 'Browse Server' buttons in the dialogs of CKEditor. Not for untrusted input, e.g. forms used by visitors.
    static function ckeditor_config( &$config, $f ){
        if( !$f->trust_mode ) return;
        $config['filebrowserBrowseUrl'] = self::link( 'file' );
        $config['filebrowserImageBrowseUrl'] = self::link( 'image' );
        $config['filebrowserFlashBrowseUrl'] = self::link( 'flash' );
    }

    // JavaScript and CSS added to the pages of the admin-panel (not to the file manager itself)
    static function admin_js(){
        global $FUNCS;
        $FUNCS->add_js( self::editor_js() );
    }

    // Animated icon shown while waiting, as a CSS image: an SVG that rotates by itself. It is encoded, so it contains no quotes.
    static function spinner(){
        return 'url(data:image/svg+xml,' . rawurlencode(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40" fill="none" stroke="#663d2d" stroke-width="4">'
            . '<circle cx="20" cy="20" r="17" stroke-opacity=".2"/>'
            . '<path d="M20 3a17 17 0 0 1 17 17" stroke-linecap="round"><animateTransform attributeName="transform" type="rotate" from="0 20 20" to="360 20 20" dur=".8s" repeatCount="indefinite"/></path>'
            . '</svg>'
        ) . ')';
    }

    // The modal was made for KCFinder: make it larger. Couch still uses the 'kcfinder-iframe' class for it.
    // The background of the iframe is visible until the file manager arrives from the server: put the spinner there.
    static function admin_css(){
        global $FUNCS;
        $FUNCS->add_css( 'div.kcfinder-iframe .mfp-content{max-width:1200px;} .kcfinder-iframe .mfp-iframe-scaler{padding-top:0;height:82vh;min-height:320px;} div.kcfinder-iframe .mfp-iframe-scaler iframe{background:#f5f5f5 ' . self::spinner() . ' center/48px no-repeat;}' );
    }

    // On-page editing ('inline' addon) prints its own links in the pages of the site
    static function page_output( &$html ){
        if( strpos($html, "editor.config['filebrowserBrowseUrl']")===false ) return;

        $html = str_replace(
            array( 'includes/kcfinder/browse.php?', 'includes/fileuploader/browser/browser.html?Type=Image', 'includes/fileuploader/browser/browser.html' ),
            array( self::URL . '?', str_replace(K_ADMIN_URL, '', self::link('image')), str_replace(K_ADMIN_URL, '', self::link('file')) ),
            $html
        );
        $pos = strripos( $html, '</body>' );
        if( $pos!==false ){
            $html = substr( $html, 0, $pos ) . '<script>' . self::editor_js() . '</script>' . substr( $html, $pos );
        }
    }

    // CKEditor would open the file manager in a separate browser window: this opens it in a modal, as image/file regions do.
    // It replaces the popup() method of the editors, but only for our own URL. CKEditor may be loaded later
    // than this script, so the replacement is done at the first click, key or touch (once: see proto.popup.kfm).
    // EFileManagerClose() is called by the file manager after a file has been chosen.
    static function editor_js(){
        ob_start(); ?>
        (function(){
            function patch(){
                var proto = window.CKEDITOR && CKEDITOR.editor && CKEDITOR.editor.prototype;
                if( !proto || !proto.popup || proto.popup.kfm ) return;
                var original = proto.popup;
                proto.popup = function( url ){
                    if( url.indexOf('<?php echo self::URL; ?>')<0 ) return original.apply( this, arguments );
                    var box = document.createElement( 'div' );
                    box.style.cssText = 'position:fixed;top:0;right:0;bottom:0;left:0;z-index:100000;background:rgba(0,0,0,.6);display:flex;align-items:center;justify-content:center';
                    box.innerHTML = '<div style="position:relative;width:94%;max-width:1200px;height:82vh"><button type="button" style="position:absolute;right:-6px;top:-40px;width:40px;height:40px;border:0;background:none;color:#fff;font:28px Arial;cursor:pointer">&times;</button><iframe style="display:block;width:100%;height:100%;border:0;background:#f5f5f5 <?php echo self::spinner(); ?> center/48px no-repeat"></iframe></div>';
                    window.EFileManagerClose = function(){
                        if( box.parentNode ) box.parentNode.removeChild( box );
                        window.EFileManagerClose = null;
                    };
                    box.querySelector( 'button' ).onclick = window.EFileManagerClose;
                    box.querySelector( 'iframe' ).src = url;
                    document.body.appendChild( box );
                    return true;
                };
                proto.popup.kfm = true;
            }
            document.addEventListener( 'mousedown', patch, true );
            document.addEventListener( 'keydown', patch, true );
            document.addEventListener( 'touchstart', patch, true );
        })();
<?php
        return ob_get_clean();
    }

    /* ======================================== Requests ======================================== */

    // Entry point of the requests made by the browser. Couch has already been loaded: see the end of the file.
    static function run(){
        global $FUNCS, $AUTH, $Config, $__GET;

        // discard anything printed while Couch was loading: it would corrupt JSON and images
        while( ob_get_level() ) ob_end_clean();
        if( session_id() ) session_write_close(); // do not make parallel requests (e.g. thumbnails) wait for each other

        $FUNCS->dispatch_event( 'efilemanager_alter_config', array(&self::$cfg) );
        self::load_language();

        // Couch filters $_GET, which could alter the names of the files: $__GET is its untouched copy.
        // This is why every value is validated here and in 'Paths'.
        $get = is_array( $__GET ) ? $__GET : $_GET;
        $act = isset( $get['act'] ) && is_string( $get['act'] ) ? $get['act'] : '';

        // the page can be shown only in a frame of the same site
        header( 'X-Content-Type-Options: nosniff' );
        header( "Content-Security-Policy: frame-ancestors 'self'" );
        header( 'Referrer-Policy: same-origin' );

        try{
            // same event used by KCFinder to let in users who are not admins
            $allowed = 0;
            $FUNCS->dispatch_event( 'kcfinder_alter_access', array(&$allowed) );
            if( $AUTH->user->access_level < K_ACCESS_LEVEL_ADMIN && !$allowed ){
                throw new Exception( self::t('Access denied. Please log in again.'), 403 );
            }
            $nonce = isset( $get['nonce'] ) && is_string( $get['nonce'] ) ? $get['nonce'] : '';
            if( $nonce==='' || !$FUNCS->check_nonce(self::NONCE, $nonce) ){
                throw new Exception( self::t('The session has expired. Please reload the page.'), 403 );
            }

            // unknown types become 'file'
            self::$type = isset( $get['type'] ) && is_string( $get['type'] ) && isset( self::$cfg['extensions'][$get['type']] ) ? $get['type'] : 'file';
            $base = rtrim( $Config['UserFilesAbsolutePath'], '/' );
            self::$root = $base . '/' . self::$type;
            self::$root_url = $Config['k_append_url'] . $Config['UserFilesPath'] . self::$type . '/';
            self::$thumbs = $base . '/.thumbs/fm/' . self::$type;
            self::$thumbs_url = $Config['k_append_url'] . $Config['UserFilesPath'] . '.thumbs/fm/' . self::$type . '/';
            if( !is_dir(self::$root) ) self::make_dir( self::$root );

            // not validated yet: each action does it with dir() or clean_path()
            $dir = isset( $get['dir'] ) && is_string( $get['dir'] ) ? $get['dir'] : '';

            if( $act==='' ){
                self::page( $dir, $nonce );
                return;
            }
            if( $act==='thumb' ){
                self::act_thumb( $dir );
                return;
            }

            // from here on, only POST requests: a simple link must not be able to change or delete files
            if( $_SERVER['REQUEST_METHOD']!=='POST' ) throw new Exception( 'POST required', 405 );
            // permissions. 'paste' needs the one of the operation that was started, copy or cut
            if( isset(self::$cfg['allow'][$act]) || $act==='paste' ){
                $right = ( $act==='paste' ) ? ( self::post('mode')==='move' ? 'move' : 'copy' ) : $act;
                if( empty(self::$cfg['allow'][$right]) ) throw new Exception( self::t('You are not allowed to do this.'), 403 );
            }

            switch( $act ){
                case 'list':     $res = self::act_list( $dir ); break;
                case 'tree':     $res = array( 'tree'=>self::tree('') ); break;
                case 'upload':   $res = self::act_upload( $dir ); break;
                case 'mkdir':    $res = self::act_mkdir( $dir ); break;
                case 'rename':   $res = self::act_rename( $dir ); break;
                case 'delete':   $res = self::act_delete( $dir ); break;
                case 'paste':    $res = self::act_paste( $dir ); break;
                case 'download': self::act_download( $dir ); return;
                default: throw new Exception( 'Unknown action', 400 );
            }
            self::json( $res );
        }
        catch( Exception $e ){
            // exceptions with a code are refused requests, those without are messages for the user (HTTP status 200)
            if( $e->getCode()>=400 ) http_response_code( $e->getCode() );
            if( $act==='' || $act==='thumb' || $act==='download' ){
                header( 'Content-Type: text/plain; charset=utf-8' );
                echo $e->getMessage();
            }
            else{
                self::json( array('error'=>$e->getMessage()) );
            }
        }
    }

    // Sends the answer of an action
    static function json( $data ){
        header( 'Content-Type: application/json; charset=utf-8' );
        header( 'Cache-Control: no-store' );
        echo json_encode( $data );
    }

    // A text value from the POST data, '' if missing
    static function post( $key ){
        return isset( $_POST[$key] ) && is_string( $_POST[$key] ) ? $_POST[$key] : '';
    }

    // Loads lang/xx.php. The English texts used in the code are the keys, so English needs no file.
    static function load_language(){
        $code = self::$cfg['language'] ? self::$cfg['language'] : ( defined('K_ADMIN_LANG') ? K_ADMIN_LANG : 'en' );
        $code = strtolower( $code );
        $file = dirname( __FILE__ ) . '/lang/' . $code . '.php';
        if( preg_match('/^[a-z]{2,3}([_-][a-z0-9]+)?$/', $code) && is_file($file) ){
            $labels = include( $file );
            if( is_array($labels) ){
                self::$labels = array_filter( $labels, 'strlen' );
                self::$lang = str_replace( '_', '-', $code );
            }
        }
    }

    // Translates a text. '%s' is replaced by $value.
    static function t( $text, $value='' ){
        $text = isset( self::$labels[$text] ) ? self::$labels[$text] : $text;
        return str_replace( '%s', $value, $text );
    }

    /* ========================================= Paths ========================================== */

    // Normalizes a path relative to the root of the current type. Throws if it could lead elsewhere.
    // Terms used below:
    //   path   relative to self::$root, without leading slash: 'holidays/photo.jpg'. The root is ''.
    //   abs    full path on the disk
    // Whatever comes from the browser must go through clean_path(), dir() or items() before being used.
    static function clean_path( $path ){
        $parts = array();
        foreach( explode('/', $path) as $part ){
            if( $part==='' ) continue;
            if( !self::valid_name($part) ) throw new Exception( self::t('Invalid name.') );
            $parts[] = $part;
        }
        $path = implode( '/', $parts );
        if( self::is_hidden($path) ) throw new Exception( self::t('Folder not found.') );
        return $path;
    }

    // A single file or folder name. Names starting with a dot are refused: this covers '..', '.htaccess' and '.thumbs'.
    static function valid_name( $name ){
        return $name!=='' && $name[0]!=='.' && !preg_match( DIRECTORY_SEPARATOR==='\\' ? '#[\x00-\x1f/\\\\:]#' : '#[\x00-\x1f/\\\\]#', $name );
    }

    // Is it one of the 'hidden' folders of the settings, or something inside it?
    static function is_hidden( $path ){
        foreach( self::$cfg['hidden'] as $hidden ){
            if( stripos(self::$type.'/'.$path.'/', trim($hidden, '/').'/')===0 ) return true;
        }
        return false;
    }

    // A folder containing a reserved one cannot be deleted or moved
    static function check_reserved( $path ){
        foreach( self::$cfg['hidden'] as $hidden ){
            if( stripos(trim($hidden, '/').'/', self::$type.'/'.$path.'/')===0 ) throw new Exception( self::t('This folder is reserved: "%s".', basename($path)) );
        }
    }

    // Adds a name to a path. The root is '', so a simple concatenation would give '/name'.
    static function join( $dir, $name ){
        return $dir==='' ? $name : $dir . '/' . $name;
    }

    // From path to full path on the disk
    static function abs( $path ){
        return $path==='' ? self::$root : self::$root . '/' . $path;
    }

    // Validates a folder sent by the browser and checks that it exists
    static function dir( $dir ){
        $dir = self::clean_path( $dir );
        if( !is_dir(self::abs($dir)) ) throw new Exception( self::t('Folder not found.') );
        return $dir;
    }

    // Names of files/folders sent by the browser, all of them inside $dir
    static function items( $dir ){
        $names = json_decode( self::post('items'), true );
        $items = array();
        foreach( is_array($names) ? $names : array() as $name ){
            if( !is_string($name) || !self::valid_name($name) ) throw new Exception( self::t('Invalid name.') );
            $path = self::clean_path( self::join($dir, $name) );
            if( !file_exists(self::abs($path)) ) throw new Exception( self::t('"%s" no longer exists.', $name) );
            $items[] = $path;
        }
        if( !$items ) throw new Exception( self::t('Nothing selected.') );
        return $items;
    }

    // ext() and stem() split a name: 'photo.JPG' gives 'jpg' and 'photo'
    static function ext( $name ){
        return strtolower( pathinfo($name, PATHINFO_EXTENSION) );
    }

    static function stem( $name ){
        $ext = pathinfo( $name, PATHINFO_EXTENSION );
        return $ext==='' ? rtrim( $name, '.' ) : substr( $name, 0, -strlen($ext)-1 );
    }

    // Turns any text into a name that is safe in a URL ('My Photo' gives 'my-photo'), as Couch does with the names of the pages
    static function slug( $name ){
        global $FUNCS;
        return $FUNCS->get_clean_url( $name );
    }

    // Finds a free name: photo.jpg, photo-1.jpg, photo-2.jpg ...
    static function unique( $dir_abs, $name ){
        $ext = self::ext( $name );
        $stem = self::stem( $name );
        for( $x=1; file_exists($dir_abs.'/'.$name); $x++ ){
            $name = $stem . '-' . $x . ( $ext==='' ? '' : '.'.$ext );
        }
        return $name;
    }

    // Creates a folder, and its parents if needed. The umask is suspended to get exactly the 'dir_perms' of the settings.
    static function make_dir( $path ){
        $mask = umask( 0 );
        $ok = @mkdir( $path, self::$cfg['dir_perms'], true );
        umask( $mask );
        clearstatcache();
        return $ok || is_dir( $path );
    }

    // Names inside a folder, in natural order (2 comes before 10), without the names that are not valid
    static function scan( $abs ){
        $names = @scandir( $abs );
        $out = array();
        foreach( is_array($names) ? $names : array() as $name ){
            if( self::valid_name($name) && preg_match('//u', $name) ) $out[] = $name; // names not in utf-8 cannot be handled by the browser
        }
        natcasesort( $out );
        return array_values( $out );
    }

    /* ======================================== Thumbnails ====================================== */

    // Couch saves its own thumbnails beside the image: photo.jpg -> photo-100x80.jpg
    static function couch_thumbs( $path ){
        $dir = dirname( self::abs($path) );
        $name = basename( $path );
        $regex = '/^' . preg_quote( self::stem($name), '/' ) . '(-\d+x\d+\.' . preg_quote( self::ext($name), '/' ) . ')$/i';
        $out = array();
        foreach( (array)@scandir($dir) as $file ){
            if( preg_match($regex, (string)$file, $m) && is_file($dir.'/'.$file) ) $out[$file] = $m[1];
        }
        return $out; // name => suffix
    }

    // Preview of an image: same path inside .thumbs/fm, as jpg for photos and as png for formats that can be transparent
    static function thumb_file( $path ){
        $ext = self::ext( $path );
        return self::$thumbs . '/' . $path . ( $ext==='jpg' || $ext==='jpeg' ? '.jpg' : '.png' );
    }

    // Deletes the preview of a file that has been deleted, moved or renamed. A new one is made when needed.
    static function drop_thumb( $path ){
        $thumb = self::thumb_file( $path );
        if( is_file($thumb) ) @unlink( $thumb );
        // left by KCFinder
        $old = dirname( dirname(self::$thumbs) ) . '/' . self::$type . '/' . $path;
        if( is_file($old) ) @unlink( $old );
    }

    // Formats that browsers can show, so they get a preview
    static function is_image( $name ){
        return in_array( self::ext($name), array('jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'svg') );
    }

    // Small images and drawings are shown as they are
    static function needs_thumb( $name, $size ){
        return self::is_image( $name ) && $size>=30000 && self::ext( $name )!=='svg';
    }

    // Loads an image with GD, whatever its format. Returns false if it cannot be done: the caller must have a fallback.
    static function open_image( $file ){
        $info = @getimagesize( $file );
        if( !$info || !$info[0] || !$info[1] || !function_exists('imagecreatetruecolor') ) return false;

        // enough memory? (5 bytes per pixel, plus the copy)
        $limit = trim( (string)ini_get('memory_limit') );
        $bytes = (float)$limit * pow( 1024, (int)strpos('_KMG', strtoupper(substr($limit, -1))) );
        if( $bytes>0 && $info[0]*$info[1]*5 + 8000000 > $bytes - memory_get_usage() ) return false;

        // the keys are the IMAGETYPE_XXX constants, as numbers because old versions of PHP do not have them all
        $create = array( 1=>'imagecreatefromgif', 2=>'imagecreatefromjpeg', 3=>'imagecreatefrompng', 6=>'imagecreatefrombmp', 18=>'imagecreatefromwebp', 19=>'imagecreatefromavif' );
        if( !isset($create[$info[2]]) || !function_exists($create[$info[2]]) ) return false;
        $img = @call_user_func( $create[$info[2]], $file );
        if( !$img ) return false;

        // photos taken with a phone can be stored rotated, with the right orientation in the EXIF data
        if( $info[2]==2 && function_exists('exif_read_data') ){
            $exif = @exif_read_data( $file );
            $turn = array( 3=>180, 6=>-90, 8=>90 );
            if( isset($exif['Orientation'], $turn[$exif['Orientation']]) ) $img = imagerotate( $img, $turn[$exif['Orientation']], 0 );
        }
        return $img;
    }

    // Saves a copy of the image that fits in the given box
    static function resize( $file, $target, $max_w, $max_h, $format ){
        $img = self::open_image( $file );
        if( !$img ) return false;
        $w = imagesx( $img );
        $h = imagesy( $img );
        $ratio = min( 1, $max_w ? $max_w/$w : 1, $max_h ? $max_h/$h : 1 );
        $nw = max( 1, (int)round($w*$ratio) );
        $nh = max( 1, (int)round($h*$ratio) );
        $new = imagecreatetruecolor( $nw, $nh );
        // keep the transparency
        if( $format!=='jpg' ){
            imagealphablending( $new, false );
            imagesavealpha( $new, true );
            imagefill( $new, 0, 0, imagecolorallocatealpha($new, 255, 255, 255, 127) );
        }
        imagecopyresampled( $new, $img, 0, 0, 0, 0, $nw, $nh, $w, $h );
        if( $format==='png' ) $ok = @imagepng( $new, $target );
        elseif( $format==='webp' ) $ok = function_exists( 'imagewebp' ) && @imagewebp( $new, $target, self::$cfg['quality'] );
        else $ok = @imagejpeg( $new, $target, self::$cfg['quality'] );
        if( $ok ) @chmod( $target, self::$cfg['file_perms'] );
        return $ok;
    }

    // Is there a preview, not older than the image? $time is the one of the image
    static function has_thumb( $thumb, $time ){
        return is_file( $thumb ) && filemtime( $thumb )>=$time;
    }

    // Creates the preview of an image. It is written with another name first: a list requested in the meantime must not find half a file.
    static function make_thumb( $path ){
        $thumb = self::thumb_file( $path );
        $tmp = $thumb . '.' . uniqid() . '.tmp';
        self::make_dir( dirname($thumb) );
        $ok = self::resize( self::abs($path), $tmp, self::$cfg['thumb_size'], self::$cfg['thumb_size'], substr($thumb, -3) ) && @rename( $tmp, $thumb );
        if( !$ok && is_file($tmp) ) @unlink( $tmp );
        // two requests can make the same preview together: on Windows only one can replace the file
        clearstatcache();
        return $ok || self::has_thumb( $thumb, filemtime(self::abs($path)) );
    }

    // Sends the preview of an image. It is made the first time, and again if the image has changed.
    // After that act_list() gives the address of the preview, and this method is no longer called: loading Couch for each image is slow.
    static function act_thumb( $path ){
        $path = self::clean_path( $path );
        $file = self::abs( $path );
        if( !is_file($file) || !self::is_image($path) ) throw new Exception( 'Not found', 404 );

        $thumb = self::thumb_file( $path );
        if( !self::has_thumb($thumb, filemtime($file)) && !self::make_thumb($path) ){
            if( filesize($file)>3000000 ) throw new Exception( 'No preview', 404 );
            header( 'Location: ' . self::url($path) ); // cannot be scaled: let the browser do it
            return;
        }
        header( 'Content-Type: image/' . (substr($thumb, -3)==='jpg' ? 'jpeg' : 'png') );
        header( 'Cache-Control: private, max-age=604800' );
        header( 'Content-Length: ' . filesize($thumb) );
        readfile( $thumb );
    }

    // Public address of a file
    static function url( $path, $root='' ){
        return ( $root==='' ? self::$root_url : $root ) . implode( '/', array_map('rawurlencode', explode('/', $path)) );
    }

    /* ========================================= Actions ======================================== */

    // All the folders, with their subfolders in 'sub'. Links to other folders are skipped, as they could create endless loops.
    static function tree( $dir ){
        $out = array();
        foreach( self::scan(self::abs($dir)) as $name ){
            $path = self::join( $dir, $name );
            if( !is_dir(self::abs($path)) || is_link(self::abs($path)) || self::is_hidden($path) ) continue;
            $out[] = array( 'name'=>$name, 'path'=>$path, 'sub'=>self::tree($path) );
        }
        return $out;
    }

    // Content of a folder: first the folders, then the files. The interface does the sorting and the search.
    static function act_list( $dir ){
        $dir = self::dir( $dir );
        $abs = self::abs( $dir );
        $dirs = $files = array();
        $names = self::scan( $abs );
        // names in lowercase, to find quickly if a file exists
        $lookup = array_flip( array_map('strtolower', $names) );

        foreach( $names as $name ){
            $path = self::join( $dir, $name );
            $file = $abs . '/' . $name;
            if( is_dir($file) ){
                if( !self::is_hidden($path) ) $dirs[] = array( 'name'=>$name, 'dir'=>1, 'size'=>0, 'time'=>(int)@filemtime($file) );
                continue;
            }
            // thumbnails made by Couch are not shown, as long as their image is there
            if( preg_match('/^(.+)-\d+x\d+(\.[^.]+)$/', $name, $m) && isset($lookup[strtolower($m[1].$m[2])]) ) continue;

            $size = (int)@filesize( $file );
            $time = (int)@filemtime( $file );
            $thumb = 0; // 0: not an image, 1: to be requested, 2: the file itself
            if( self::is_image($name) ) $thumb = self::needs_thumb( $name, $size ) ? 1 : 2;
            $item = array( 'name'=>$name, 'size'=>$size, 'time'=>$time, 'thumb'=>$thumb, 'url'=>self::url($path) );
            if( $thumb==1 ){
                // the preview is ready: the browser can load it without going through PHP
                $ready = self::thumb_file( $path );
                if( self::has_thumb($ready, $time) ) $item['small'] = self::url( substr($ready, strlen(self::$thumbs)+1), self::$thumbs_url ) . '?t=' . filemtime( $ready );
            }
            $files[] = $item;
        }
        return array( 'dir'=>$dir, 'items'=>array_merge($dirs, $files), 'writable'=>is_writable($abs) );
    }

    // Checked before every change, to give a clear message instead of a generic failure
    static function check_writable( $dir ){
        if( !is_writable(self::abs($dir)) ) throw new Exception( self::t('The folder is not writable.') );
    }

    // Creates a folder. The name can differ from the one typed by the user, so it is sent back.
    static function act_mkdir( $dir ){
        $dir = self::dir( $dir );
        self::check_writable( $dir );
        $name = self::slug( self::post('name') );
        if( $name==='' ) throw new Exception( self::t('Invalid name.') );
        $path = self::clean_path( self::join($dir, $name) );
        if( file_exists(self::abs($path)) ) throw new Exception( self::t('"%s" already exists.', $name) );
        if( !self::make_dir(self::abs($path)) ) throw new Exception( self::t('Cannot create the folder.') );
        return array( 'name'=>$name );
    }

    // Receives one file (the interface sends them one at a time) and saves it with a clean and unique name.
    // Checks: extension among those of the settings, never a script (even if added there by mistake), valid content.
    static function act_upload( $dir ){
        $dir = self::dir( $dir );
        self::check_writable( $dir );
        $file = isset( $_FILES['file'] ) ? $_FILES['file'] : null;
        if( !$file || !is_string($file['name']) ) throw new Exception( self::t('The file is too large.') ); // over post_max_size PHP discards everything
        if( $file['error'] ){
            $too_large = in_array( $file['error'], array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE) );
            throw new Exception( $too_large ? self::t('The file is too large.') : self::t('Upload failed.').' ('.$file['error'].')' );
        }

        $ext = self::ext( $file['name'] );
        if( !in_array($ext, explode(' ', self::$cfg['extensions'][self::$type])) || preg_match('/^(ph(p\d*|tml|ar|ps|t)|cgi|pl|py|asp|aspx|jsp|sh|exe|htaccess)$/', $ext) ){
            throw new Exception( self::t('This type of file is not allowed.') );
        }
        self::check_content( $file['tmp_name'], $ext );

        $stem = self::slug( self::stem($file['name']) );
        $name = self::unique( self::abs($dir), ($stem==='' ? 'file' : $stem) . '.' . $ext );
        $target = self::abs( self::join($dir, $name) );
        if( !@move_uploaded_file($file['tmp_name'], $target) ) throw new Exception( self::t('Upload failed.') );
        @chmod( $target, self::$cfg['file_perms'] );

        // scale down large images. A temporary file is used, so a failure leaves the original in place.
        $w = self::$cfg['max_width'];
        $h = self::$cfg['max_height'];
        if( ($w || $h) && in_array($ext, array('jpg', 'jpeg', 'png', 'webp')) ){
            $info = @getimagesize( $target );
            if( $info && (($w && $info[0]>$w) || ($h && $info[1]>$h)) ){
                $tmp = $target . '.tmp';
                if( self::resize($target, $tmp, $w, $h, $ext==='jpeg' ? 'jpg' : $ext) ) @rename( $tmp, $target );
                elseif( is_file($tmp) ) @unlink( $tmp );
            }
        }
        // make the preview now, so the folder is shown at once
        clearstatcache();
        if( self::needs_thumb($name, filesize($target)) ) self::make_thumb( self::join($dir, $name) );
        return array( 'name'=>$name );
    }

    // The content must match the extension, and svg/xml files must not contain scripts
    static function check_content( $file, $ext ){
        $types = array( 'jpg'=>2, 'jpeg'=>2, 'png'=>3, 'gif'=>1, 'webp'=>18 );
        if( isset($types[$ext]) ){
            $info = @getimagesize( $file );
            // a png named .jpg is harmless, anything that is not an image is refused
            $ok = $info && in_array( $info[2], $types );
        }
        elseif( $ext==='avif' ){
            $ok = in_array( (string)@file_get_contents($file, false, null, 4, 8), array('ftypavif', 'ftypavis', 'ftypmif1') );
        }
        elseif( $ext==='svg' || $ext==='xml' ){
            // a NUL means utf-16, entities could be used to hide a script
            $data = (string)@file_get_contents( $file );
            $bad = ( $ext==='svg' )
                ? '/<!ENTITY|<([\w.-]+:)?(script|foreignObject|iframe|embed|object|handler)\b|<\?xml-stylesheet|[\s"\'\/]on[a-z]+\s*=|(java|vb)script\s*:|data\s*:\s*text\/html|&#/i'
                : '/<!ENTITY|<\?xml-stylesheet|w3\.org\/(1999\/xhtml|2000\/svg)|xmlns[^=]*=\s*("[^"]*|\'[^\']*)&#/i';
            $ok = strpos( $data, "\0" )===false && preg_match( $bad, $data )===0;
            if( $ext==='svg' ) $ok = $ok && stripos( $data, '<svg' )!==false;
        }
        else{
            $ok = true;
        }
        if( !$ok ) throw new Exception( self::t('The content of the file is not valid.') );
    }

    // Renames one file or folder
    static function act_rename( $dir ){
        $dir = self::dir( $dir );
        self::check_writable( $dir );
        $items = self::items( $dir );
        $path = $items[0];
        $old = basename( $path );
        $is_dir = is_dir( self::abs($path) );
        $stem = self::slug( self::post('name') );
        if( $stem==='' ) throw new Exception( self::t('Invalid name.') );

        $ext = $is_dir ? '' : pathinfo( $old, PATHINFO_EXTENSION ); // the extension never changes
        $name = $stem . ( $ext==='' ? '' : '.'.$ext );
        if( $name===$old ) return array( 'name'=>$name );
        $new = self::clean_path( self::join($dir, $name) );
        if( file_exists(self::abs($new)) && strtolower($name)!==strtolower($old) ) throw new Exception( self::t('"%s" already exists.', $name) );

        $thumbs = $is_dir ? array() : self::couch_thumbs( $path );
        self::relocate( $path, $new, $thumbs );
        return array( 'name'=>$name );
    }

    // Renames/moves a file, with the thumbnails made by Couch, or a folder
    static function relocate( $path, $new, $thumbs ){
        self::check_reserved( $path );
        if( !@rename(self::abs($path), self::abs($new)) ) throw new Exception( self::t('Cannot move or rename "%s".', basename($path)) );
        foreach( $thumbs as $thumb=>$suffix ){
            $to = dirname( self::abs($new) ) . '/' . self::stem( basename($new) ) . $suffix;
            if( !file_exists($to) ) @rename( dirname(self::abs($path)).'/'.$thumb, $to );
        }
        if( is_dir(self::abs($new)) ) self::remove( self::$thumbs.'/'.$path );
        else self::drop_thumb( $path );
    }

    // Deletes a file, or a folder with everything inside. Links are deleted, not followed. Returns false if something is left.
    static function remove( $abs ){
        if( !is_dir($abs) || is_link($abs) ) return !file_exists( $abs ) && !is_link( $abs ) ? true : @unlink( $abs );
        $ok = true;
        foreach( (array)@scandir($abs) as $name ){
            if( $name!=='.' && $name!=='..' && $name!==false ) $ok = self::remove( $abs.'/'.$name ) && $ok;
        }
        return @rmdir( $abs ) && $ok;
    }

    // Deletes the selected items. It goes on after a failure and reports all the problems together.
    static function act_delete( $dir ){
        $dir = self::dir( $dir );
        $errors = array();
        $items = self::items( $dir );
        foreach( $items as $path ) self::check_reserved( $path );
        foreach( $items as $path ){
            $abs = self::abs( $path );
            $is_dir = is_dir( $abs );
            $thumbs = $is_dir ? array() : self::couch_thumbs( $path );
            if( !self::remove($abs) ){
                $errors[] = self::t( 'Cannot delete "%s".', basename($path) );
                continue;
            }
            foreach( $thumbs as $thumb=>$suffix ) @unlink( dirname($abs).'/'.$thumb );
            if( $is_dir ) self::remove( self::$thumbs.'/'.$path );
            else self::drop_thumb( $path );
        }
        return $errors ? array( 'error'=>implode("\n", $errors) ) : array( 'ok'=>1 );
    }

    // Copies or moves the selected items from the folder 'from' to $dir. A copy never overwrites: it gets a new name.
    static function act_paste( $dir ){
        $dir = self::dir( $dir );
        self::check_writable( $dir );
        $from = self::dir( self::post('from') );
        $move = self::post( 'mode' )==='move';
        $errors = array();

        foreach( self::items($from) as $path ){
            $name = basename( $path );
            $is_dir = is_dir( self::abs($path) );
            try{
                if( !$move ){
                    if( $is_dir ) throw new Exception( self::t('Folders cannot be copied: "%s".', $name) );
                    $new = self::unique( self::abs($dir), $name );
                    $target = self::abs( self::join($dir, $new) );
                    if( !@copy(self::abs($path), $target) ) throw new Exception( self::t('Cannot copy "%s".', $name) );
                    @chmod( $target, self::$cfg['file_perms'] );
                    // pages using the copy may need the same thumbnails
                    foreach( self::couch_thumbs($path) as $thumb=>$suffix ){
                        $to = dirname( $target ) . '/' . self::stem( $new ) . $suffix;
                        if( !file_exists($to) ) @copy( dirname(self::abs($path)).'/'.$thumb, $to );
                    }
                    continue;
                }
                if( $from===$dir ) continue;
                if( $is_dir && strpos($dir.'/', $path.'/')===0 ) throw new Exception( self::t('A folder cannot be moved into itself.') );
                $new = self::join( $dir, $name );
                if( file_exists(self::abs($new)) ) throw new Exception( self::t('"%s" already exists.', $name) );
                self::relocate( $path, $new, $is_dir ? array() : self::couch_thumbs($path) );
            }
            catch( Exception $e ){
                $errors[] = $e->getMessage();
            }
        }
        return $errors ? array( 'error'=>implode("\n", $errors) ) : array( 'ok'=>1 );
    }

    // Sends one file as it is, more files or folders as a zip
    static function act_download( $dir ){
        $dir = self::dir( $dir );
        $items = self::items( $dir );
        @set_time_limit( 0 );

        if( count($items)==1 && is_file(self::abs($items[0])) ){
            self::send( self::abs($items[0]), basename($items[0]) );
            return;
        }
        if( !class_exists('ZipArchive') ) throw new Exception( self::t('The server cannot create zip files: download one file at a time.') );
        $tmp = tempnam( sys_get_temp_dir(), 'kfm' );
        $zip = new ZipArchive();
        if( $zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE)!==true ) throw new Exception( self::t('Cannot create the zip file.') );
        foreach( $items as $path ) self::zip_add( $zip, $path, basename($path) );
        $ok = $zip->close();
        if( $ok && is_file($tmp) ){
            self::send( $tmp, (count($items)==1 ? basename($items[0]) : ($dir==='' ? self::$type : basename($dir))) . '.zip' );
        }
        @unlink( $tmp );
        if( !$ok ) throw new Exception( self::t('Cannot create the zip file.') );
    }

    // Adds a file, or a folder with its content, to the zip
    static function zip_add( $zip, $path, $name ){
        $abs = self::abs( $path );
        if( !is_dir($abs) ){
            $zip->addFile( $abs, $name );
            return;
        }
        $zip->addEmptyDir( $name );
        if( is_link($abs) ) return;
        foreach( self::scan($abs) as $sub ){
            $sub_path = self::join( $path, $sub );
            if( !self::is_hidden($sub_path) ) self::zip_add( $zip, $sub_path, $name.'/'.$sub );
        }
    }

    // Sends a file as a download. The name is given twice: in plain ASCII for old browsers, and in UTF-8.
    // The cookie tells the interface that the download has started, see download in ACTIONS.
    static function send( $file, $name ){
        if( preg_match('/^\d{1,20}$/', self::post('token')) ) setcookie( 'kfm_download', self::post('token') );
        header( 'Content-Type: application/octet-stream' );
        header( 'Content-Length: ' . filesize($file) );
        header( 'Cache-Control: no-store' );
        header( 'Content-Disposition: attachment; filename="' . preg_replace('/[^\w .()-]/', '_', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name) );
        readfile( $file );
    }

    // Largest file accepted by PHP, in bytes: the lower of its two limits ('8M', '512K' ... are converted). 0 = no limit.
    static function max_upload(){
        $max = 0;
        foreach( array('upload_max_filesize', 'post_max_size') as $key ){
            $val = trim( (string)ini_get($key) );
            $bytes = (float)$val * pow( 1024, (int)strpos('_KMG', strtoupper(substr($val, -1))) );
            if( $bytes>0 && (!$max || $bytes<$max) ) $max = $bytes;
        }
        return $max;
    }

    /* ======================================== Interface ======================================= */

    // Prints the interface: HTML skeleton, CSS and JavaScript, all inline.
    // Buttons, folders and files are created by the script, which receives its settings in $data (the 'C' object).
    static function page( $dir, $nonce ){
        // Couch passes the folder of the current value of the region, preceded by the type
        $start = null;
        if( strpos($dir.'/', self::$type.'/')===0 ){
            try{
                $start = self::dir( preg_replace('#(^|/)\.(?=/|$)#', '', substr($dir, strlen(self::$type)+1)) );
            }
            catch( Exception $e ){}
        }
        $allow = array_map( 'intval', self::$cfg['allow'] );
        $exts = array_values( array_filter(explode(' ', self::$cfg['extensions'][self::$type])) );
        // JSON_HEX_XXX: no character can close the script tag or be read as HTML
        $data = json_encode( array(
            'type'=>self::$type, 'nonce'=>$nonce, 'start'=>$start, 'allow'=>$allow, 'exts'=>$exts,
            'max'=>self::max_upload(), 'icons'=>K_SYSTEM_THEME_URL.'assets/open-iconic.svg', 'lang'=>self::$lang, 'labels'=>(object)self::$labels,
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

        header( 'Content-Type: text/html; charset=utf-8' );
        header( 'Cache-Control: no-store' );
?>
<!DOCTYPE html>
<html lang="<?php echo self::$lang; ?>" dir="<?php echo self::t('ltr')==='rtl' ? 'rtl' : 'ltr'; ?>">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?php echo htmlspecialchars( self::t('File manager') ); ?></title>
        <!-- images of the admin-panel used by efilemanager.css, which cannot contain PHP -->
        <style>
            :root {
                --img-check:url("<?php echo K_SYSTEM_THEME_URL; ?>includes/admin/images/check.svg");
                --img-stripe:url("<?php echo K_SYSTEM_THEME_URL; ?>includes/admin/images/stripe.svg");
                --img-spin:<?php echo self::spinner(); ?>
                }
        </style>
        <link rel="stylesheet" href="efilemanager.css?v=<?php echo (int)@filemtime( dirname(__FILE__).'/efilemanager.css' ); ?>">
    </head>
    <body>
        <header id="bar"></header>
        <main>
            <nav id="tree"></nav>
            <section>
                <div id="crumbs"></div>
                <div id="files" class="grid" role="listbox" aria-multiselectable="true" tabindex="0">
                <div id="head"></div>
                <div id="box" role="presentation">
                </div></div>
                <!-- visible from the start, hidden by wait() when the first folder has been loaded -->
                <div id="busy" class="now" role="status"><span class="spin"></span><span id="busy_text"><?php echo htmlspecialchars( self::t('Loading...') ); ?></span></div>
            </section>
            <div id="over" hidden></div>
            <div id="queue" hidden aria-live="polite"></div>
        </main>
        <footer>
            <div id="info" aria-live="polite"></div>
            <div id="version">eFilemanager v<?php echo htmlspecialchars( self::$cfg['version'] ); ?></div>
        </footer>
        <div id="toast" role="alert" hidden></div>
        <div id="menu" hidden></div>
        <dialog id="ask">
            <form method="dialog">
                <p></p>
                <input type="text" autocomplete="off">
                <div class="acts"></div>
            </form>
        </dialog>
        <dialog id="view"></dialog>
        <input type="file" id="pick" multiple hidden>
        <script>
            (function(){
                'use strict';
                // C: settings coming from PHP (see $data above)
                // $: element by id
                // T: translated text, '%s' is replaced by value
                var C = <?php echo $data; ?>;
                var $ = function(id) {
                    return document.getElementById(id);
                };
                var T = function(text, value) {
                    return (C.labels[text] || text).replace('%s', function() {
                        return value;
                    });
                };

                // the icons are those of the admin-panel, except for the scissors that it does not have
                var ICONS = {
                    upload: 'cloud-upload',
                    mkdir: 'plus',
                    rename: 'pencil',
                    copy: 'layers',
                    paste: 'clipboard',
                    'delete': 'trash',
                    download: 'data-transfer-download',
                    preview: 'zoom-in',
                    choose: 'check'
                };
                // icon shown for the files without a preview, chosen by extension
                var KINDS = [
                    [/^(jpe?g|png|gif|webp|avif|bmp|svg|tiff?)$/, 'image'],
                    [/^(docx?|odt|rtf|txt|pdf)$/, 'document'],
                    [/^(xlsx?|ods|csv)$/, 'spreadsheet'],
                    [/^(pptx?|odp)$/, 'monitor'],
                    [/^(zip|rar|7z|t?gz|gzip|tar)$/, 'box'],
                    [/^(mp3|wav|wma|ogg|m4a|flac|aiff|weba|mid)$/, 'musical-note'],
                    [/^(mp4|m4v|webm|mov|avi|wmv|mpe?g|ogv|flv|asf)$/, 'video'],
                    [/^(xml|vsd|swf)$/, 'code']
                ];

                // HTML of an icon: a key of ICONS, or directly the name of an icon of the sprite (open-iconic.svg)
                function icon( name ){
                    if( name==='cut' ) return '<svg class="i line" viewBox="0 0 8 8" aria-hidden="true"><circle cx="1.6" cy="6.3" r="1.1"/><circle cx="6.4" cy="6.3" r="1.1"/><path d="M2.2 5.3L5.8 .2M5.8 5.3L2.2 .2"/></svg>';
                    return '<svg class="i" aria-hidden="true"><use href="' + C.icons + '#' + ( ICONS[name] || name ) + '"></use></svg>';
                }

                // shorthand to create an element. The text is never read as HTML, so the names of the files are safe
                function el( tag, cls, text ){
                    var e = document.createElement( tag );
                    if( cls ) e.className = cls;
                    if( text!==undefined ) e.textContent = text;
                    return e;
                }
                // remembers a value in the browser, or reads it if value is missing. It can be disabled: then nothing is remembered
                function store( key, value ){
                    try{
                        if( value===undefined ) return localStorage.getItem( 'kfm_' + key );
                        localStorage.setItem( 'kfm_' + key, value );
                    }catch( e ){ return null; }
                }
                // size(), date() and join() format a number of bytes, a Unix time and a path
                function size( n ){
                    var units = ['B', 'KB', 'MB', 'GB'], x = 0;
                    while( n>=1024 && x<3 ){ n /= 1024; x++; }
                    return n.toLocaleString( C.lang, {maximumFractionDigits: x && n<10 ? 1 : 0} ) + ' ' + units[x];
                }
                function date( t ){ return new Date( t*1000 ).toLocaleString( C.lang, {dateStyle:'short', timeStyle:'short'} ); }
                function join( dir, name ){ return dir ? dir + '/' + name : name; }

                // ---- state
                // dir:       current folder ('' is the root)
                // items:     its content, as sent by act_list(): {name, dir, size, time, thumb, url, small}
                // shown:     the items visible now, filtered by the search and sorted. The elements refer to it with data-n
                // sel:       names of the selected items
                // anchor:    name of the last item clicked, where a Shift selection starts
                // clip:      what was cut or copied: {mode:'move' or 'copy', from:folder, names:[...]}
                // writable:  can the current folder be changed?
                // tree:      all the folders; opened: paths of those expanded
                // loading:   number of the last request for a folder, to ignore late answers
                // lists:     the last folders seen, by path: they are shown at once while the server is asked for news. See open()
                // no_small:  the web server does not allow direct access to the previews: ask PHP for them
                // waiting:   number of operations in progress, see wait()
                var dir = '',
                    items = [],
                    shown = [],
                    sel = new Set(),
                    anchor = null,
                    clip = null,
                    writable = true,
                    tree = [],
                    opened = new Set(),
                    loading = 0,
                    lists = new Map(),
                    no_small = false,
                    waiting = 0;
                var view = store('view') === 'list' ? 'list' : 'grid';
                var sort = /^(name|time|size)$/.test(store('sort')) ? store('sort') : 'name';
                var desc = store('desc') === '1';

                // ---- cache
                // It lasts as long as the tab of the browser, so it is still there when the file manager is opened again.
                // keep(): saves a value, or removes it if it does not fit. kept(): reads it
                function keep( key, value ){
                    key = 'kfm_' + key + '_' + C.type;
                    try{ sessionStorage.setItem( key, JSON.stringify(value) ); }
                    catch( e ){ try{ sessionStorage.removeItem( key ); }catch( e ){} }
                }
                function kept( key ){
                    try{ return JSON.parse( sessionStorage.getItem('kfm_' + key + '_' + C.type) ) || []; }catch( e ){ return []; }
                }
                // adds the content of a folder. Only the last 10 are kept
                function remember( r ){
                    lists.delete( r.dir );
                    lists.set( r.dir, r );
                    if( lists.size>10 ) lists.delete( lists.keys().next().value );
                    keep( 'lists', Array.from(lists) );
                }
                // called after every change to the files
                function forget(){
                    lists.clear();
                    keep( 'lists', [] );
                }

                // ---- server
                // link(): address of an action. post(): calls it and returns a Promise with the answer; errors go to its catch()
                function link( act, path ){
                    return '?act=' + act + '&type=' + C.type + '&nonce=' + encodeURIComponent( C.nonce ) + '&dir=' + encodeURIComponent( path===undefined ? dir : path );
                }
                // shows the spinner with a text, and returns the function that removes it. More operations can overlap: the last one hides it
                function wait( text ){
                    var on = true;
                    waiting++;
                    $('busy_text').textContent = text;
                    $('busy').hidden = false;
                    return function(){
                        if( !on ) return;
                        on = false;
                        if( --waiting ) return;
                        $('busy').hidden = true;
                        $('busy').className = '';
                    };
                }
                // quiet: do not show the spinner
                function post( act, data, path, quiet ){
                    var body = new FormData();
                    // the tree is loaded in the background
                    var stop = act==='tree' || quiet ? function(){} : wait( T(act==='list' ? 'Loading...' : 'Please wait...') );
                    for (var key in data || {}) body.append(key, data[key]);
                    // never send an empty form
                    body.append('ajax', 1);
                    return fetch(link(act, path), {
                        method: 'POST',
                        body: body,
                        credentials: 'same-origin'
                    }).then(function(r) {
                        return r.json().catch(function() {
                            throw new Error(T('Unexpected response from the server.'));
                        });
                    }).then(function(r) {
                        if (r.error) throw new Error(r.error);
                        return r;
                    }).finally(function() {
                        stop();
                        if (act !== 'list' && act !== 'tree') forget();
                    });
                }
                var toast_timer;
                // shows an error for some seconds. It accepts an Error or a text, so it can be used as .catch( toast )
                function toast( e ){
                    $('toast').innerHTML = icon( 'circle-x' );
                    $('toast').append( el('span', '', e.message || e) );
                    $('toast').hidden = false;
                    clearTimeout( toast_timer );
                    toast_timer = setTimeout( function(){ $('toast').hidden = true; }, 6000 );
                }

                // ---- loading
                // opens a folder and selects the given names, if any (e.g. the files just uploaded).
                // A folder in the cache is shown immediately, then drawn again only if the server says that something is different
                function open( path, select ){
                    var id = ++loading, old = lists.get( path ), stopped = false;
                    // do not wait for the previews of the folder being left: the browser makes few requests at a time
                    if( path!==dir ) $('box').querySelectorAll( '.wait img' ).forEach( function( img ){
                        img.onerror = null;
                        img.removeAttribute( 'src' );
                        stopped = true;
                    });
                    if( old ) show( old, select );
                    return post( 'list', {}, path, !!old ).then( function( r ){
                        // another folder was opened in the meantime
                        if( id!==loading ) return;
                        remember( r );
                        if( !old || JSON.stringify( r )!==JSON.stringify( old ) ) show( r, select, !!old );
                    }, function( e ){
                        lists.delete( path );
                        if( stopped && !old && id===loading ) draw();
                        throw e;
                    });
                }
                // shows the content of a folder. again: it was already on screen, so keep selection and position
                function show( r, select, again ){
                    var top = again ? $('files').scrollTop : 0, names = again ? Array.from( sel ) : select || [];
                    if( r.dir!==dir ) $('search').value = '';
                    dir = r.dir;
                    items = r.items;
                    writable = r.writable;
                    sel = new Set( names.filter( function( n ){ return items.some( function( i ){ return i.name===n; } ); } ) );
                    if( !again ) anchor = select && select[0] || null;
                    store( 'dir_' + C.type, dir );
                    // expand the parents of this folder in the tree
                    dir.split( '/' ).reduce( function( path, part ){
                        if( path ) opened.add( path );
                        return join( path, part );
                    }, '' );
                    draw();
                    draw_tree();
                    if( !waiting ) $('busy').hidden = true; // at the start, when the folder comes from the cache
                    var first = again ? null : $('files').querySelector( '.sel' );
                    if( first ) first.scrollIntoView( {block:'nearest'} );
                    else $('files').scrollTop = top;
                }
                function load_tree(){
                    return post( 'tree' ).then( function( r ){
                        if( JSON.stringify( r.tree )===JSON.stringify( tree ) ) return;
                        tree = r.tree;
                        keep( 'tree', tree );
                        draw_tree();
                    });
                }
                function reload( select ){ return open( dir, select ).catch( toast ); }

                // ---- drawing
                // redraws files, head of the list and path. Called when content, sorting, search or view change
                function draw(){
                    var q = $('search').value.trim().toLowerCase();
                    shown = items.filter( function( i ){ return !q || i.name.toLowerCase().indexOf( q )>=0; } );
                    shown.sort( function( a, b ){
                        // folders always come first
                        if( !a.dir!==!b.dir ) return a.dir ? -1 : 1;
                        if( sort!=='name' && a[sort]!==b[sort] ) return ( a[sort] - b[sort] ) * ( desc ? -1 : 1 );
                        return a.name.localeCompare( b.name, C.lang, {numeric:true, sensitivity:'base'} ) * ( sort==='name' && desc ? -1 : 1 );
                    });
                    var box = $('box');
                    $('files').className = view;
                    box.textContent = '';
                    draw_head();
                    shown.forEach( function( i, n ){
                        var e = el( 'div', 'item' + ( i.dir ? ' folder' : '' ) ), pic = el( 'div', 'pic' );
                        e.id = 'i' + n;
                        e.setAttribute( 'role', 'option' );
                        e.dataset.n = n;
                        e.title = i.name + ( i.dir ? '' : '\n' + size( i.size ) + ' · ' + date( i.time ) );
                        e.draggable = !!C.allow.move;
                        if( i.dir ){
                            pic.innerHTML = icon( 'folder' );
                            e.dataset.path = join( dir, i.name );
                        }
                        else if( i.thumb ){
                            var img = new Image();
                            img.loading = 'lazy';
                            img.alt = '';
                            img.draggable = false;
                            // the server can take a while to make the preview of a large image
                            pic.className = 'pic wait';
                            img.onload = function(){ pic.className = 'pic'; };
                            // thumb 2: small image, used as it is. 1: the preview, from its file if it is ready or else from PHP, which makes it.
                            // The time avoids old copies in the cache of the browser
                            var direct = i.small && !no_small;
                            img.onerror = function(){
                                if( !direct ){ no_picture( pic, i ); return; }
                                direct = false;
                                no_small = true;
                                img.src = link( 'thumb', join(dir, i.name) ) + '&t=' + i.time;
                            };
                            img.src = i.thumb===2 ? i.url + '?t=' + i.time : direct ? i.small : link( 'thumb', join(dir, i.name) ) + '&t=' + i.time;
                            pic.append( img );
                        }
                        else no_picture( pic, i );
                        var check = el( 'span', 'check' ), acts = el( 'div', 'acts' );
                        check.setAttribute( 'aria-hidden', 'true' );
                        acts.setAttribute( 'aria-hidden', 'true' );
                        // small icons on each item. data-run is the name of the action, see the click handler
                        ['preview', 'rename', 'delete'].forEach( function( name ){
                            if( !allowed( name ) || !ACTIONS[name].on( [i] ) ) return;
                            var a = el( 'span', 'act' + ( name==='delete' ? ' del' : '' ) );
                            a.innerHTML = icon( name );
                            a.title = T( ACTIONS[name].label );
                            a.dataset.run = name;
                            acts.append( a );
                        });
                        e.append( check, pic, acts, el('div', 'name', i.name), el('div', 'size', i.dir ? '' : size( i.size )), el('div', 'time', date( i.time )) );
                        box.append( e );
                    });
                    if( !shown.length ) box.append( el('div', '', q ? T('No results.') : T('This folder is empty.')) ), box.lastChild.id = 'empty';

                    var crumbs = $('crumbs'), path = '';
                    crumbs.textContent = '';
                    ( dir ? [''].concat( dir.split('/') ) : [''] ).forEach( function( part, n ){
                        path = join( path, part );
                        var b = el( 'button', '', n ? part : T('Home') );
                        b.type = 'button';
                        b.dataset.path = path;
                        if( n ) crumbs.insertAdjacentHTML( 'beforeend', icon('chevron-right') );
                        else b.insertAdjacentHTML( 'afterbegin', icon('home') );
                        crumbs.append( b );
                    });
                    mark();
                }
                // icon and extension, for files that are not images or whose preview failed
                function no_picture( pic, i ){
                    var ext = i.name.indexOf('.')>0 ? i.name.split('.').pop().toLowerCase() : '', kind = KINDS.filter( function( k ){ return k[0].test( ext ); } )[0];
                    pic.className = 'pic none';
                    pic.innerHTML = icon( kind ? kind[1] : 'file' );
                    pic.append( el('span', 'ext', ext.slice(0, 5)) );
                }
                // sorts by 'name', 'size' or 'time'. Choosing the same one again reverses the order
                function set_sort( by ){
                    desc = by===sort ? !desc : by!=='name'; // the most recent and the largest first
                    sort = by;
                    store( 'sort', sort );
                    store( 'desc', desc ? '1' : '0' );
                    $('sort').value = sort;
                    draw();
                }
                // head of the list view: select all and the sortable columns
                function draw_head(){
                    var head = $('head'), all = el( 'span', 'check' );
                    all.id = 'all';
                    all.title = T('Select all');
                    all.onclick = function(){
                        var on = shown.length && shown.every( function( i ){ return sel.has( i.name ); } );
                        sel.clear();
                        if( !on ) shown.forEach( function( i ){ sel.add( i.name ); } );
                        mark();
                    };
                    head.replaceChildren( all );
                    [['name', 'Name'], ['size', 'Size'], ['time', 'Date']].forEach( function( c ){
                        var b = el( 'button', c[0] + '-h' + ( sort===c[0] ? ' on' : '' ), T(c[1]) );
                        b.type = 'button';
                        b.insertAdjacentHTML( 'beforeend', icon( sort===c[0] && !desc ? 'caret-top' : 'caret-bottom' ) );
                        b.onclick = function(){ set_sort( c[0] ); };
                        head.append( b );
                    });
                    head.append( el('span', 'acts-h') );
                }
                // redraws the folders on the left. data-path makes them clickable and able to receive dragged items
                function draw_tree(){
                    function node( n, level ){
                        var root = !level;
                        var li = el( 'li' ), row = el( 'div', 'node' ), twist = el( 'button', 'twist' ), go = el( 'button', 'go' ), is_open = root || opened.has( n.path );
                        twist.type = go.type = 'button';
                        if( n.sub.length && !root ){
                            twist.innerHTML = icon( is_open ? 'chevron-bottom' : 'chevron-right' );
                            twist.setAttribute( 'aria-label', n.name );
                            twist.setAttribute( 'aria-expanded', is_open );
                            twist.onclick = function(){ if( !opened.delete( n.path ) ) opened.add( n.path ); draw_tree(); };
                        }
                        else{ twist.disabled = true; twist.tabIndex = -1; }
                        go.innerHTML = icon( root ? 'home' : 'folder' );
                        row.style.setProperty( '--level', root ? 1 : level-1 );
                        go.append( el('span', '', n.name) );
                        go.dataset.path = n.path;
                        go.title = n.name;
                        if( n.path===dir ) row.className += ' on';
                        if( root ) row.append( go ); else row.append( twist, go );
                        li.append( row );
                        if( n.sub.length && is_open ){
                            var ul = el( 'ul' );
                            n.sub.forEach( function( s ){ ul.append( node(s, level+1) ); } );
                            li.append( ul );
                        }
                        return li;
                    }
                    var ul = el( 'ul' );
                    ul.append( node({name:T('Home'), path:'', sub:tree}, 0) );
                    $('tree').replaceChildren( ul );
                }

                // ---- selection
                // selected items, as objects
                function picked(){ return items.filter( function( i ){ return sel.has( i.name ); } ); }
                // updates everything that depends on the selection, without redrawing the files
                function mark(){
                    $('files').querySelectorAll( '.item' ).forEach( function( e ){
                        var i = shown[e.dataset.n], on = sel.has( i.name );
                        e.classList.toggle( 'sel', on );
                        e.classList.toggle( 'cut', !!clip && clip.mode==='move' && clip.from===dir && clip.names.indexOf( i.name )>=0 );
                        e.setAttribute( 'aria-selected', on );
                        if( i.name===anchor ) $('files').setAttribute( 'aria-activedescendant', e.id );
                    });
                    var p = picked(), total = 0;
                    p.forEach( function( i ){ total += i.size; } );
                    $('info').textContent = p.length===1 ? p[0].name + ( p[0].dir ? '' : ' (' + size( p[0].size ) + ', ' + date( p[0].time ) + ')' )
                        : p.length ? T('%s selected', p.length) + ' (' + size( total ) + ')'
                        : T('%s items', items.length) + ( writable ? '' : ' · ' + T('The folder is not writable.') );
                    for( var name in ACTIONS ){
                        var b = $('b_' + name);
                        if( b ) b.disabled = !ACTIONS[name].on( p );
                    }
                    if( $('b_paste') ){
                        $('b_paste').querySelector( '.lbl' ).textContent = clip ? clip.names.length : '';
                        $('b_paste').querySelector( '.lbl' ).hidden = !clip;
                    }
                    $('all').classList.toggle( 'on', shown.length>0 && shown.every(function( i ){ return sel.has( i.name ); }) );
                }
                // selects the item number n of shown. With the event, Ctrl/Cmd adds or removes it and Shift selects a range
                function select( n, e ){
                    var name = shown[n].name;
                    if( e && e.shiftKey && anchor!==null ){
                        var from = shown.findIndex( function( i ){ return i.name===anchor; } );
                        if( from<0 ) from = n;
                        if( !e.ctrlKey && !e.metaKey ) sel.clear();
                        shown.slice( Math.min(from, n), Math.max(from, n)+1 ).forEach( function( i ){ sel.add( i.name ); } );
                    }
                    else{
                        if( e && (e.ctrlKey || e.metaKey) ){ if( !sel.delete( name ) ) sel.add( name ); }
                        else{ sel.clear(); sel.add( name ); }
                        anchor = name;
                    }
                    mark();
                }

                // ---- dialogs
                // asks for a confirmation, or for a text if value is given (even '').
                // ok: label of the button; bad: true for the red one.
                // The Promise is resolved only if the user confirms: after Cancel, nothing happens
                function ask( text, ok, value, bad ){
                    var d = $('ask'), input = d.querySelector( 'input' ), acts = d.querySelector( '.acts' );
                    d.querySelector( 'p' ).textContent = text;
                    input.hidden = value===undefined;
                    input.value = value || '';
                    acts.textContent = '';
                    var no = el( 'button', 'btn', T('Cancel') ), yes = el( 'button', 'btn ' + ( bad ? 'bad' : 'main' ), ok );
                    no.type = 'button';
                    no.onclick = function(){ d.close( '' ); };
                    yes.value = 'ok';
                    acts.append( no, yes );
                    d.returnValue = '';
                    d.showModal();
                    if( value===undefined ) yes.focus(); else{ input.focus(); input.select(); }
                    return new Promise( function( done ){
                        d.onclose = function(){
                            $('files').focus( {preventScroll:true} );
                            var v = input.value.trim();
                            if( d.returnValue==='ok' && (value===undefined || v) ) done( value===undefined ? true : v );
                        };
                    });
                }

                // ---- actions
                // the names of the items, in the format expected by items() in PHP
                function names( p ){ return JSON.stringify( p.map(function( i ){ return i.name; }) ); }
                // moves or copies to the folder 'to', then refreshes
                function put( mode, from, list, to ){
                    return post( 'paste', {mode:mode, from:from, items:JSON.stringify(list)}, to ).catch( toast ).then( function(){ load_tree().catch( toast ); return reload( list ); } );
                }
                // gives the address of the file to the page that opened the file manager, and closes it.
                // CKEditor: the URL has CKEditorFuncNum, the number of the function to call.
                // Regions of Couch: the page has a KCFinder object with a callBack function, which also closes the modal
                function choose( p ){
                    var url = p[0].url, m = /[?&]CKEditorFuncNum=(\d+)/.exec( location.search ), up = null, i;
                    var hosts = [ window.parent!==window ? window.parent : null, window.opener ];
                    // the modal is in the parent page, a separate window has an opener. If they belong to another site, reading them fails
                    for( i=0; i<hosts.length; i++ ){
                        try{
                            if( hosts[i] && ( m ? hosts[i].CKEDITOR : hosts[i].KCFinder ) ){ up = hosts[i]; break; }
                        }catch( e ){}
                    }
                    // not opened by Couch: just show the file
                    if( !up ){ window.open( url, '_blank', 'noopener' ); return; }
                    if( m ) up.CKEDITOR.tools.callFunction( +m[1], url );
                    else up.KCFinder.callBack( url );
                    if( up===window.opener ) window.close();
                    else if( up.EFileManagerClose ) up.EFileManagerClose();
                }
                // conditions used below: something is selected, exactly one file is selected
                var has = function( p ){ return p.length>0; };
                var file = function( p ){ return p.length===1 && !p[0].dir; };
                // removes the spinner of the current download, if any
                var downloading = function(){};
                // All the actions, in the order of the toolbar. The buttons are created from this list; menu and keyboard refer to it by name.
                //   label  English text, translated when shown
                //   allow  name of the permission in the settings, if it differs from the key ('any': copy or move)
                //   foot   1: the button is in the footer
                //   on     given the selected items, can the action be used now?
                //   run    executes it on the selected items
                var ACTIONS = {
                    upload:{ label:'Upload', on:function(){ return writable; }, run:function(){ $('pick').click(); } },
                    mkdir:{ label:'New folder', on:function(){ return writable; }, run:function(){
                        ask( T('Name of the new folder:'), T('Create'), '' ).then( function( name ){
                            return post( 'mkdir', {name:name} ).then( function( r ){ load_tree().catch( toast ); return reload( [r.name] ); } );
                        }).catch( toast );
                    } },
                    choose:{ label:'Choose', foot:1, on:file, run:choose },
                    preview:{ label:'Preview', on:file, run:function( p ){
                        var i = p[0], video = /\.(mp4|webm|ogv|m4v)$/i.test( i.name );
                        if( !i.thumb && !video ){ window.open( i.url, '_blank', 'noopener' ); return; }
                        var d = $('view'), m = el( video ? 'video' : 'img' ), text = el( 'p', '', i.name + ' (' + size( i.size ) + ')' ), b = el( 'button', 'btn', T('Close') );
                        // d is used again for the next preview: ignore what arrives after closing
                        var ready = function(){ if( m.isConnected ) d.className = ''; };
                        d.className = 'wait';
                        m.onerror = m.onloadeddata = ready;
                        if( video ) m.controls = true;
                        else m.onload = function(){ ready(); if( m.naturalWidth ) text.textContent += ' · ' + m.naturalWidth + ' × ' + m.naturalHeight; };
                        m.src = i.url + '?t=' + i.time;
                        b.onclick = function(){ d.close(); };
                        d.onclose = function(){ d.textContent = ''; $('files').focus( {preventScroll:true} ); };
                        d.replaceChildren( m, text, b );
                        d.showModal();
                    } },
                    download:{ label:'Download', on:has, run:function( p ){
                        // a real form, sent to the hidden iframe: the browser downloads the file without leaving the page
                        var f = el( 'form' ), i = el( 'input' ), t = el( 'input' );
                        f.method = 'post';
                        f.action = link( 'download' );
                        f.target = 'kfm_download';
                        i.type = 'hidden'; i.name = 'items'; i.value = names( p );
                        // the browser does not tell when a download starts: the server sends the token back in a cookie
                        t.type = 'hidden'; t.name = 'token'; t.value = Date.now();
                        f.append( i, t );
                        f.hidden = true;
                        document.body.append( f );
                        downloading(); // a new download replaces the one being prepared
                        var stop = wait( T('Preparing the download...') );
                        var timer = setInterval( function(){
                            if( document.cookie.split('; ').indexOf( 'kfm_download=' + t.value )>=0 ) downloading();
                        }, 300 );
                        downloading = function(){ clearInterval( timer ); stop(); };
                        f.submit();
                        f.remove();
                    } },
                    rename:{ label:'Rename', on:function( p ){ return writable && p.length===1; }, run:function( p ){
                        var i = p[0], dot = i.dir ? -1 : i.name.lastIndexOf( '.' );
                        ask( T('New name:'), T('Rename'), dot>0 ? i.name.slice( 0, dot ) : i.name ).then( function( name ){
                            return post( 'rename', {items:names(p), name:name} ).then( function( r ){ if( i.dir ) load_tree().catch( toast ); return reload( [r.name] ); } );
                        }).catch( toast );
                    } },
                    cut:{ label:'Cut', allow:'move', on:function( p ){ return writable && has( p ); }, run:function( p ){ clip = {mode:'move', from:dir, names:p.map(function( i ){ return i.name; })}; mark(); } },
                    copy:{ label:'Copy', on:function( p ){ return has( p ) && !p.some(function( i ){ return i.dir; }); }, run:function( p ){ clip = {mode:'copy', from:dir, names:p.map(function( i ){ return i.name; })}; mark(); } },
                    paste:{ label:'Paste', allow:'any', on:function(){ return !!clip && writable; }, run:function(){
                        var c = clip;
                        if( c.mode==='move' ) clip = null;
                        put( c.mode, c.from, c.names, dir );
                    } },
                    'delete':{ label:'Delete', on:function( p ){ return writable && has( p ); }, run:function( p ){
                        var text = p.length===1 ? T('Delete "%s"?', p[0].name) : T('Delete %s items?', p.length);
                        if( p.some(function( i ){ return i.dir; }) ) text += '\n' + T('Everything inside the folders will be deleted too.');
                        ask( text + '\n' + T('Pages using these files will no longer find them.'), T('Delete'), undefined, true ).then( function(){
                            return post( 'delete', {items:names(p)} ).catch( toast ).then( function(){ load_tree().catch( toast ); return reload(); } );
                        });
                    } }
                };
                // is the action permitted by the settings? The server checks it again
                function allowed( name ){
                    var a = ACTIONS[name].allow || name;
                    if( a==='any' ) return C.allow.move || C.allow.copy;
                    return C.allow[a]===undefined || C.allow[a];
                }
                // executes an action on the selected items, if possible
                function run( name ){
                    var p = picked();
                    if( allowed( name ) && ACTIONS[name].on( p ) ) ACTIONS[name].run( p );
                }

                // ---- toolbar
                // buttons and fields of the header. The id of each button is 'b_' + name of the action
                ( function(){
                    var bar = $('bar'),
                        create = el('div', 'group'),
                        edit = el('div', 'group');
                    for (var name in ACTIONS)
                        if (allowed(name))(function(name) {
                            var a = ACTIONS[name],
                                text = a.foot || name === 'upload' || name === 'mkdir',
                                b = el('button', 'btn' + (a.foot ? ' main' : '') + (text ? '' : ' icon'));
                            b.type = 'button';
                            b.id = 'b_' + name;
                            b.title = T(a.label);
                            b.setAttribute('aria-label', b.title);
                            b.innerHTML = icon(name);
                            if (text || name === 'paste') b.append(el('span', 'lbl', b.title));
                            b.onclick = function() {
                                run(name);
                            };
                            (a.foot ? document.querySelector('footer') : text ? create : edit).append(b);
                        })(name);

                    var search = el('div', 'search'),
                        q = el('input'),
                        select = el('div', 'select'),
                        s = el('select'),
                        views = el('div', 'group');
                    q.type = 'search';
                    q.id = 'search';
                    q.placeholder = T('Search in this folder');
                    q.setAttribute('aria-label', q.placeholder);
                    q.oninput = function() {
                        sel.clear();
                        draw();
                    };
                    search.append(q);
                    search.insertAdjacentHTML('beforeend', icon('magnifying-glass'));
                    s.id = 'sort';
                    s.title = T('Sort by');
                    s.setAttribute('aria-label', s.title);
                    [
                        ['name', 'Name'],
                        ['time', 'Date'],
                        ['size', 'Size']
                    ].forEach(function(o) {
                        s.append(new Option(T(o[1]), o[0]));
                    });
                    s.value = sort;
                    s.onchange = function() {
                        set_sort(s.value);
                    };
                    select.append(s);
                    select.insertAdjacentHTML('beforeend', icon('caret-bottom'));
                    [
                        ['grid', 'Grid view', 'grid-three-up'],
                        ['list', 'List view', 'list']
                    ].forEach(function(v) {
                        var b = el('button', 'btn icon');
                        b.type = 'button';
                        b.id = 'v_' + v[0];
                        b.title = T(v[1]);
                        b.setAttribute('aria-label', b.title);
                        b.innerHTML = icon(v[2]);
                        b.onclick = function() {
                            view = v[0];
                            store('view', view);
                            face();
                            draw();
                        };
                        views.append(b);
                    });
                    // shows which view is active
                    function face() {
                        views.childNodes.forEach(function(b) {
                            b.classList.toggle('on', b.id === 'v_' + view);
                            b.setAttribute('aria-pressed', b.id === 'v_' + view);
                        });
                    }
                    face();
                    bar.append(create, edit, el('span', 'space'), search, select, views);
                    var frame = el('iframe');
                    frame.name = 'kfm_download';
                    frame.hidden = true;
                    frame.onload = function() { // only errors are shown: real downloads never load here
                        downloading();
                        try {
                            var text = frame.contentDocument.body.textContent.trim();
                            if (text) toast(text);
                        } catch (e) {}
                    };
                    document.body.append(frame);
                    $('over').innerHTML = icon('upload');
                    $('over').append(T('Drop the files here to upload them'));
                    $('pick').accept = C.exts.map(function(e) {
                        return '.' + e;
                    }).join(',');
                })();

                // ---- mouse
                // element of the file or folder where the event happened, or null
                function item_at( e ){ return e.target.closest ? e.target.closest( '.item' ) : null; }
                // was the last tap made with a finger? Double taps are not reliable, so folders open with a second tap
                var touch = false;
                document.addEventListener( 'pointerdown', function( e ){ touch = e.pointerType==='touch'; }, true );
                $('files').addEventListener( 'click', function( e ){
                    var i = item_at( e ), one = i && shown[i.dataset.n];
                    var act = e.target.closest( '[data-run]' );
                    if( act ){ select( +i.dataset.n ); run( act.dataset.run ); }
                    else if( i && e.target.closest( '.check' ) ){
                        if( e.shiftKey ) select( +i.dataset.n, e );
                        else{ if( !sel.delete( one.name ) ) sel.add( one.name ); anchor = one.name; mark(); }
                    }
                    else if( e.target.closest( '#head' ) ) return;
                    else if( touch && one && one.dir && sel.size===1 && sel.has( one.name ) ) enter( one ); // second tap on a folder
                    else if( i ) select( +i.dataset.n, e );
                    else{ sel.clear(); mark(); }
                });
                $('files').addEventListener( 'dblclick', function( e ){
                    var i = item_at( e );
                    if( e.target.closest( '.check,.act' ) ) return;
                    if( i && !( touch && shown[i.dataset.n].dir ) ) enter( shown[i.dataset.n] );
                });
                // double click or Enter: opens a folder, chooses a file
                function enter( i ){
                    if( i.dir ) open( join(dir, i.name) ).catch( toast );
                    else choose( [i] );
                }
                // one handler for each container: it also works for the elements created later
                [ $('tree'), $('crumbs') ].forEach( function( box ){
                    box.addEventListener( 'click', function( e ){
                        var b = e.target.closest( '[data-path]' );
                        if( b ) open( b.dataset.path ).catch( toast );
                    });
                });
                // menu of the right button: on an item, or on the empty area
                $('files').addEventListener( 'contextmenu', function( e ){
                    e.preventDefault();
                    var i = item_at( e ), menu = $('menu');
                    if( i && !sel.has( shown[i.dataset.n].name ) ) select( +i.dataset.n );
                    if( !i ){ sel.clear(); mark(); }
                    menu.textContent = '';
                    ( i ? ['choose', 'preview', 'download', 'rename', 'cut', 'copy', 'delete'] : ['upload', 'mkdir', 'paste'] ).forEach( function( name ){
                        if( !allowed( name ) || !ACTIONS[name].on( picked() ) ) return;
                        var b = el( 'button' );
                        b.innerHTML = icon( name );
                        b.append( T(ACTIONS[name].label) );
                        b.onclick = function(){ menu.hidden = true; run( name ); };
                        b.onmouseenter = function(){ b.focus(); };
                        menu.append( b );
                    });
                    if( !menu.firstChild ) return;
                    menu.hidden = false;
                    menu.style.left = Math.max( 4, Math.min(e.clientX, innerWidth - menu.offsetWidth - 4) ) + 'px';
                    menu.style.top = Math.max( 4, Math.min(e.clientY, innerHeight - menu.offsetHeight - 4) ) + 'px';
                    menu.firstChild.focus();
                });
                document.addEventListener( 'pointerdown', function( e ){ if( !$('menu').contains( e.target ) ) $('menu').hidden = true; } );

                // ---- keyboard
                document.addEventListener( 'keydown', function( e ){
                    // the menu is open: the keys are for it
                    if( !$('menu').hidden ){
                        var b = document.activeElement;
                        if( e.key==='Escape' ){ $('menu').hidden = true; $('files').focus(); }
                        else if( e.key==='ArrowDown' && b.nextSibling ) b.nextSibling.focus();
                        else if( e.key==='ArrowUp' && b.previousSibling ) b.previousSibling.focus();
                        else return;
                        e.preventDefault();
                        return;
                    }
                    // typing in a field or in a dialog
                    if( document.querySelector('dialog[open]') || e.target.closest('input,select') ) return;
                    var in_files = e.target===$('files') || e.target===document.body, ctrl = e.ctrlKey || e.metaKey, key = e.key.toLowerCase(), p = picked();
                    var keys = { f2:'rename', 'delete':'delete' }, ctrl_keys = { c:'copy', x:'cut', v:'paste' };
                    if( ctrl && key==='a' ){ shown.forEach( function( i ){ sel.add( i.name ); } ); mark(); }
                    else if( ctrl && ctrl_keys[key] ) run( ctrl_keys[key] );
                    else if( !ctrl && keys[key] ) run( keys[key] );
                    else if( key==='escape' && sel.size ){ sel.clear(); mark(); }
                    else if( !in_files ) return;
                    else if( key==='enter' && p.length===1 ) enter( p[0] );
                    else if( key==='backspace' && dir ) open( dir.split('/').slice(0, -1).join('/'), [dir.split('/').pop()] ).catch( toast );
                    else if( /^arrow|^home$|^end$/.test( key ) && shown.length ){
                        var n = shown.findIndex( function( i ){ return i.name===anchor; } ), cols = 1, all = $('box').children;
                        // number of columns: how many items are on the first row
                        if( view==='grid' ) while( cols<all.length && all[cols].offsetTop===all[0].offsetTop ) cols++;
                        var step = { arrowleft:-1, arrowright:1, arrowup:-cols, arrowdown:cols }[key];
                        var to = key==='home' ? 0 : key==='end' ? shown.length-1 : n<0 ? 0 : n + step;
                        if( to>=0 && to<shown.length ){
                            if( e.shiftKey ) sel.add( shown[to].name ), anchor = shown[to].name, mark();
                            else select( to );
                            all[to].scrollIntoView( {block:'nearest'} );
                        }
                    }
                    else return;
                    e.preventDefault();
                });

                // ---- drag and drop: files from the computer are uploaded, items are moved into a folder
                // dragged: names of the items being dragged, null if they are files from the computer. hot: highlighted folder
                var dragged = null, hot = null;
                // folder under the mouse, if the items can be dropped there
                function target( e ){
                    var t = e.target.closest ? e.target.closest( '[data-path]' ) : null;
                    if( !t || !dragged || t.dataset.path===dir ) return null;
                    // not into itself or its own subfolders
                    return dragged.some( function( n ){ return ( t.dataset.path + '/' ).indexOf( join(dir, n) + '/' )===0; } ) ? null : t;
                }
                // highlights the folder that would receive the items
                function heat( t ){
                    if( hot ) hot.classList.remove( 'drop' );
                    hot = t;
                    if( hot ) hot.classList.add( 'drop' );
                }
                document.addEventListener( 'dragstart', function( e ){
                    var i = item_at( e );
                    if( !i || !writable ){ e.preventDefault(); return; }
                    if( !sel.has( shown[i.dataset.n].name ) ) select( +i.dataset.n );
                    dragged = Array.from( sel );
                    e.dataTransfer.effectAllowed = 'move';
                    e.dataTransfer.setData( 'text/plain', dragged.join('\n') );
                });
                document.addEventListener( 'dragend', function(){ dragged = null; heat( null ); } );
                document.addEventListener( 'dragover', function( e ){
                    e.preventDefault();
                    if( dragged ){
                        heat( target(e) );
                        e.dataTransfer.dropEffect = hot ? 'move' : 'none';
                    }
                    else if( writable && C.allow.upload && Array.from( e.dataTransfer.types ).indexOf('Files')>=0 ) $('over').hidden = false;
                    else e.dataTransfer.dropEffect = 'none';
                });
                document.addEventListener( 'dragleave', function( e ){ if( !e.relatedTarget ) $('over').hidden = true; } );
                document.addEventListener( 'drop', function( e ){
                    e.preventDefault();
                    var ready = !$('over').hidden, t = target( e ), list = dragged;
                    $('over').hidden = true;
                    heat( null );
                    dragged = null;
                    if( list ){ if( t ) put( 'move', dir, list, t.dataset.path ); }
                    else if( ready ) upload( e.dataTransfer.files );
                });

                // ---- upload, one file at a time
                $('pick').onchange = function(){ upload( this.files ); this.value = ''; };
                // images pasted with Ctrl+V
                document.addEventListener( 'paste', function( e ){
                    if( writable && C.allow.upload && e.clipboardData && e.clipboardData.files.length ) upload( e.clipboardData.files );
                });
                // queue: files waiting, each with the folder where it was dropped. done: files uploaded, to be selected at the end
                var queue = [], busy = false, done = [];
                // adds files to the queue. Type and size are checked here to save time, and again by the server
                function upload( files ){
                    if( !busy ) $('queue').textContent = '';
                    Array.from( files ).forEach( function( f ){
                        var row = el( 'div', 'row', f.name ), ext = f.name.split('.').pop().toLowerCase();
                        $('queue').append( row );
                        $('queue').hidden = false;
                        if( C.exts.indexOf( ext )<0 ) fail( row, T('This type of file is not allowed.') );
                        else if( C.max && f.size>C.max ) fail( row, T('The file is too large.') + ' (' + T('max %s', size(C.max)) + ')' );
                        else{
                            var bar = el( 'progress' );
                            bar.max = 1; bar.value = 0;
                            row.append( bar );
                            queue.push( {file:f, row:row, bar:bar, dir:dir} );
                        }
                    });
                    if( !busy ) next();
                }
                // shows an error in place of the progress bar
                function fail( row, text ){
                    row.querySelectorAll( 'progress,.spin' ).forEach( function( e ){ e.remove(); } );
                    row.append( el('div', 'err', text) );
                }
                // uploads the next file. When there are no more, refreshes the folder and leaves the errors on screen
                function next(){
                    var job = queue.shift();
                    busy = !!job;
                    if( !job ){
                        var errors = $('queue').querySelector( '.err' );
                        if( errors ){
                            var b = el( 'button', 'btn', T('Close') );
                            b.type = 'button';
                            b.onclick = function(){ $('queue').hidden = true; };
                            $('queue').append( b );
                        }
                        else $('queue').hidden = true;
                        var here = done.filter( function( d ){ return d.dir===dir; } ).map( function( d ){ return d.name; } );
                        done = [];
                        if( here.length ) reload( here );
                        return;
                    }
                    // not fetch(), because it cannot tell the progress of an upload
                    var x = new XMLHttpRequest(), body = new FormData();
                    // it stays after the bar is full, while the server checks and scales down the image
                    job.row.insertBefore( el('span', 'spin'), job.row.firstChild );
                    body.append( 'file', job.file );
                    x.open( 'POST', link('upload', job.dir) );
                    x.upload.onprogress = function( e ){ if( e.lengthComputable ) job.bar.value = e.loaded / e.total; };
                    x.onload = function(){
                        var r = null;
                        try{ r = JSON.parse( x.responseText ); }catch( e ){}
                        forget();
                        if( r && r.name ){ job.row.remove(); done.push( {dir:job.dir, name:r.name} ); }
                        else fail( job.row, r && r.error || ( x.status===413 ? T('The file is too large.') : T('Upload failed.') ) );
                        next();
                    };
                    x.onerror = function(){ fail( job.row, T('Upload failed.') ); next(); };
                    x.send( body );
                }
                // warn before leaving while files are being uploaded
                window.addEventListener( 'beforeunload', function( e ){ if( busy ) e.preventDefault(); } );

                // ---- start: folder of the current value, or the last one used
                lists = new Map( kept('lists') );
                tree = kept( 'tree' );
                load_tree().catch( function(){} );
                open( C.start!==null ? C.start : store( 'dir_' + C.type ) || '' ).catch( function( e ){ return open( '' ); } ).catch( toast );
                $('files').focus();
            })();
        </script>
    </body>
</html>
<?php
    }
}

if( defined('K_COUCH_DIR') ){
    // loaded by kfunctions.php
    EFileManager::register();
}
else{
    // opened by the browser
    ob_start();
    define( 'K_COUCH_DIR', str_replace('\\', '/', dirname(dirname(dirname(realpath(__FILE__))))) . '/' );
    require_once( K_COUCH_DIR . 'header.php' );
    EFileManager::run();
}
