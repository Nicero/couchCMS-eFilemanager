# eFilemanager for CouchCMS

![Version](https://img.shields.io/badge/version-1.0-663d2d) ![CouchCMS](https://img.shields.io/badge/CouchCMS-2.4-663d2d) ![Dependencies](https://img.shields.io/badge/dependencies-none-7baf37) ![License](https://img.shields.io/badge/license-MIT-blue)

**eFilemanager an alternative filemanager for [CouchCMS](https://www.couchcms.com/) v2.4**

**Author** Enrico Tracanzan

<img width="1500" height="967" alt="eFilemanager_01" src="https://github.com/user-attachments/assets/efbaffdd-6353-4fc9-b39f-9cc885f9b31c" />
<img width="1500" height="967" alt="eFilemanager_03" src="https://github.com/user-attachments/assets/788b1de8-1cd2-4513-95f9-1c37f045d73a" />

## Features

### Files and folders

- Multiple uploads, multiple downloads (ZIP)
- Drag & drop of files and subfolders
- Rename, copy, paste, delete of files and folders
- Multiple actions on files
- Create, delete subfolders
- Double-click to access subfolders
- Cache support

### Browsing

- List view, grid view with thumbnails
- Tree view of subfolders
- Right-button contextual menu
- Image preview
- Search with autocomplete
- Sort by name, size, date

### Interface

- Layout that matches the style of CouchCMS
- Spinning indicator during file operations
- Fully responsive and mobile compatible
- Multilanguage support (language is set automatically according to CouchCMS configuration)

### Code

- Only two files (plus the language files). No dependencies
- The code avoids recent PHP syntax on purpose, because Couch also runs on old servers

---

## Install

1. Download the ZIP from GitHub (**Code > Download ZIP**) and extract it.

2. Create the folder `efilemanager/` in `couch/addons/`. You should now have `couch/addons/efilemanager/`.

3. Copy the extracted content into `couch/addons/efilemanager/`. The result should be:

   ```text
   couch/addons/efilemanager/
   ├── efilemanager.php
   ├── efilemanager.css
   └── lang/
       ├── en.php
       └── it.php
   ```

4. If not already renamed, rename `couch/addons/kfunctions.example.php` to `couch/addons/kfunctions.php`.

5. Add the following line to `couch/addons/kfunctions.php`:

   ```php
   require_once( K_COUCH_DIR.'addons/efilemanager/efilemanager.php' );
   ```

6. Disable KCFinder in `couch/config.php` by setting `K_USE_KC_FINDER` to `0`:

   ```php
   define( 'K_USE_KC_FINDER', 0 );
   ```

---

## Translations

Copy `lang/en.php` to `lang/xx.php` (`xx` = language code, lowercase) and translate the texts.

The language is automatically the one set for the admin panel (`K_ADMIN_LANG`), unless `language` is set in the settings at the top of `efilemanager.php`:

```php
'language'   => '',         // e.g. 'en', 'it'. Empty: same as K_ADMIN_LANG (in 'couch/config.php')
```

> [!NOTE]
> Any missing text is shown in English.

---

## License

Released under the [MIT License](LICENSE).


## ENJOY!
