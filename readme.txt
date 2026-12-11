=== Antil Media Manager ===
Contributors: placementstore
Donate link: https://www.placementstore.com/
Tags: google drive, cloud storage, media library, offload media, webp
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WordPress Media Library to Google Drive. Offload images, PDFs, videos, and files to cloud storage with 0% server disk space usage.

== Description ==

**Antil Media Manager** is a cloud storage and media management solution for WordPress. It connects your WordPress Media Library directly to your personal or business Google Drive account, allowing you to store media files in the cloud while minimizing server disk space usage.

Stop paying for expensive hosting storage upgrades or worrying about bloated website backups. With Antil Media Manager, every uploaded image, PDF document, video, and archive is streamed seamlessly through cloud chunking.

### Key Highlights & Features

* **Low Web Server Disk Usage:** Uploaded photos, documents, and media files are stored safely in Google Drive instead of filling up your web server disk.
* **Direct Resumable Chunked Uploads:** Upload files directly into Google Drive with HTTP chunking.
* **Next-Gen WebP Image Delivery:** Dynamically serve cloud images with fast loading speeds, optimized for Google Core Web Vitals.
* **Frontend Media File Manager:** Cloud media manager right inside your WordPress admin dashboard (Grid & List views, quick search, date filtering, bulk deletion).
* **Metadata & Social SEO Sync Tool:** Repairs image dimensions (width & height), helping eliminate Cumulative Layout Shift (CLS) and ensuring crisp WhatsApp, Facebook, and Twitter preview cards.
* **Live Hosting Storage Savings:** Real-time calculation of reclaimed server disk space during bulk migration.
* **Account-Safe File Deletion:** Deleting an image from WordPress only deletes it from Google Drive if that exact account is currently connected.
* **Universal Compatibility:** Works with WooCommerce, Elementor, Gutenberg, Rank Math, Yoast SEO, and standard WordPress themes.
* **Privacy & Security First:** Your Google account password is never stored on the server. All connections use official Google OAuth2.

### Third-Party Services Disclosure

This plugin relies on external Google APIs to authenticate your account and store/stream your cloud media assets:

* **Google Identity Services (GSI) & OAuth 2.0:** Used for secure one-click user authorization. (Script loaded: `https://accounts.google.com/gsi/client`)
* **Google Drive API (v3):** Used to create folders, upload media files in chunks, retrieve file streams, and manage cloud assets. (Endpoint: `https://www.googleapis.com/drive/v3/`)
* **Google OAuth Token Endpoint:** Used to exchange authorization codes and refresh access tokens securely in the background. (Endpoint: `https://oauth2.googleapis.com/token`)

By using this plugin, you agree to Google's terms and privacy policies:
* [Google Terms of Service](https://policies.google.com/terms)
* [Google Privacy Policy](https://policies.google.com/privacy)
* [Google Drive API Terms](https://developers.google.com/drive/terms)

*Note: Your Google account password is NEVER sent to, accessed by, or stored on your WordPress server. Access is granted strictly via OAuth2 access tokens which you can revoke anytime from your Google Account settings.*

== Installation ==

Installing Antil Media Manager takes less than 2 minutes:

1. Upload the `antil-media-manager` folder to your `/wp-content/plugins/` directory, or install it directly via the WordPress Plugins menu.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Navigate to **Antil Media Manager > Drive API Settings** in your WordPress admin menu.
4. Follow the 4 simple setup steps shown on the page to create your Google Cloud OAuth Client ID and Secret:
   * Enable the Google Drive API in Google Cloud Console.
   * Add your Authorized JavaScript Origin and Authorized Redirect URI (using the 1-click copy buttons provided).
5. Paste your **Client ID** and **Client Secret** into the settings and click **Save Settings**.
6. Switch to the **Drive Connection Settings** tab and click **Connect Google Drive**.
7. Authorize your Google account via the official Google login popup. All future media uploads will now be automatically offloaded to Google Drive.

== Frequently Asked Questions ==

= Does this plugin use my web server's disk space? =
Media files are uploaded to your Google Drive account, keeping your web hosting disk usage minimal (only temporary/cached thumbnails if enabled in uploads).

= How much free storage do I get? =
Every standard Google account comes with 15 GB of free cloud storage, and you can upgrade via Google One if you need more space.

= What happens if I switch Google accounts? =
Antil Media Manager supports multi-account scale. If you connect a new Google account, new uploads will go into the new account. Previously uploaded files remain securely stored in their original Google Drive.

= Which file formats are supported? =
All popular media formats are supported:
* **Images:** WebP, PNG, JPG, JPEG, AVIF, GIF, BMP, TIFF, HEIC.
* **Documents & Archives:** PDF, DOC, DOCX, XLS, XLSX, ZIP, RAR.
* **Video & Audio:** MP4, WEBM, MKV, MP3, WAV.

= Does this plugin work with SEO and caching plugins? =
Yes! Antil Media Manager is compatible with Rank Math SEO, Yoast SEO, WP Rocket, LiteSpeed Cache, and major WordPress themes.

= Is my Google password stored on the server? =
Never. Your password is never seen or stored. Antil Media Manager connects exclusively through Google's official OAuth 2.0 authorization system.

== Screenshots ==

1. **Drive Connection Settings:** One-click Google Drive connection with real-time status and security recommendations.
2. **Frontend Media:** Clean file manager with Grid & List views, quick search, date filtering, and bulk management.
3. **Drive API Settings:** Easy 4-step Google Cloud project setup guide with 1-click copy helpers.
4. **URL Delivery Settings:** Custom image extension delivery engine (WebP, PNG, JPG, AVIF) with live preview.
5. **Metadata & Social SEO Sync Tool:** 1-Click metadata repair tool ensuring zero layout shift and high-res social cards.
6. **Bulk Media Migration:** Complete 1-click cloud migration tool with batch chunking, live progress bar, and disk reclamation.

== Changelog ==

= 1.0.2.5 =
* Performance: Optimized Frontend Media Resync with bulk database operations for fast, timeout-free syncing on large Media Libraries.
* Fix: Automatically removes orphaned and deleted attachment records during Resync and media deletion to keep cloud media counts accurate.
* Enhancement: Added live progress spinner and detailed sync summary notice when clicking Resync.

= 1.0.2.4 =
* Security: Added active-content protection in the media proxy so scriptable formats (SVG, HTML, XML, JS) are never served inline and are forced as sandboxed downloads with `X-Content-Type-Options: nosniff`.
* Fix: Updated `ANTILMM_Cloud_Explorer::create_table()` SQL syntax for `dbDelta()` compatibility (removed `IF NOT EXISTS` and tightened `drive_id` index width).

= 1.0.2.3 =
* Security & Standards: Standardized all global symbols, classes, options, hooks, and AJAX actions under the `antilmm_` / `ANTILMM_` prefix.
* Security: Enforced nonce verification (`check_ajax_referer` / `wp_verify_nonce`) and capability checks (`manage_options` / `upload_files`) across all AJAX, form, and upload handlers.
* Enhancement: Moved all admin and uploader scripts and styles into dedicated enqueued `.js` and `.css` assets via `wp_enqueue_script()`, `wp_enqueue_style()`, `wp_add_inline_style()`, and `wp_localize_script()`.
* Compatibility: Removed direct server config file writes and shell execution; proxy caching now uses `WP_Filesystem` strictly inside `wp_upload_dir()`.
* Feature: Added Bulk Media Migration engine with live hosting storage savings banner, "Check Live Space" recalculation, and smart wildcard thumbnail cleanup.

= 1.0.2.2 =
* Feature: Added user-friendly Server Setup & Cloud Image Guide in URL Delivery Settings.
* Enhancement: Synchronized slide-in button animations and improved responsive two-column admin layout.
* Fix: Resolved blank image delivery by ensuring seamless routing to WordPress proxy.

= 1.0.2.1 =
* Feature: Added user ID column to WordPress Users list with direct profile links.
* Enhancement: Added User and Orphan media filters in Frontend Media.
* Enhancement: Streamlined card actions with modern icon-only buttons and balanced footer layout.
* Fix: Automatic synchronization and unlinking when files are removed from WordPress Media Library.

= 1.0.2.0 =
* Feature: Added universal auto-dismiss notification timer across admin panels.
* Enhancement: Converted icons to inline SVG vector graphics.
* Enhancement: Added interactive quick-select format pills in URL Delivery Settings.
* Security: Added safe file deletion with multi-account authentication check.

= 1.0.0 =
* Initial public release with Google Drive chunked uploader, streaming proxy, and metadata sync engine.

== Upgrade Notice ==

= 1.0.2.5 =
Fast bulk SQL Resync for large media libraries and automatic ghost/orphan row cleanup.
