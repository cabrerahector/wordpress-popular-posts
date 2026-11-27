<?php
/**
 * This class builds/retrieves the thumbnail image of each popular posts.
 *
 *
 * @package    WordPressPopularPosts
 * @author     Hector Cabrera <me@cabrerahector.com>
 */

namespace WordPressPopularPosts;

use FilesystemIterator;

class Image {

    /**
     * Default thumbnail.
     *
     * @since   2.2.0
     * @var     string
     */
    private $default_thumbnail = '';

    /**
     * Plugin uploads directory.
     *
     * @since   3.0.4
     * @var     array
     */
    private $uploads_dir = [];

    /**
     * Admin settings.
     *
     * @since   5.0.0
     * @var     array
     */
    private $admin_options = [];

    /**
     * Available image sizes.
     *
     * @since   5.0.0
     * @var     array
     */
    private $available_sizes = [];

    /**
     * Available image descriptors.
     *
     * @since   5.3.0
     * @var     array
     */
    private $descriptors = [];

    /**
     * Construct.
     *
     * @since   4.0.0
     * @param   array   $admin_options
     */
    public function __construct(array $admin_options)
    {
        $this->admin_options = $admin_options;

        // Set default thumbnail
        $this->default_thumbnail = plugins_url('assets/images/no_thumb.jpg', dirname(__FILE__, 1));

        if ( Helper::is_image_url($this->admin_options['tools']['thumbnail']['default']) ) {
            $this->default_thumbnail = $this->admin_options['tools']['thumbnail']['default'];
        }

        // Set uploads folder
        $this->create_cache_folder();

        // Set .htaccess file
        $this->create_htaccess_file();

        // Set descriptors
        $this->descriptors = ['1.5', '2', '2.5', '3'];
    }

    /**
     * Get WPP's uploads folder.
     *
     * @since   4.0.0
     * @access  public
     * @return  array|bool
     */
    public function get_plugin_uploads_dir()
    {
        if ( is_array($this->uploads_dir) && ! empty($this->uploads_dir) ) {
            return $this->uploads_dir;
        }
        return false;
    }

    /**
     * Returns an image.
     *
     * @since   5.0.0
     * @param   int         $post_id        Post ID
     * @param   array       $size           Image size (width & height)
     * @param   string      $source         Image source
     * @param   bool|array  $crop           Whether to crop the image or not, and if so how
     * @param   string      $build          Whether to build the image or get an existing one
     * @return  string
     */
    public function get(int $post_id, array $size, string $source, $crop = true, ?string $build = 'manual') /** @TODO: starting PHP 8.0 $crop can be declared as mixed $crop */
    {
        // Bail, $post_id is not an integer
        if ( ! is_numeric($post_id) ) {
            return '';
        }

        // Let's make sure that the image source is a known one
        if (
            ! in_array(
                $source,
                ['featured', 'first_image', 'first_attachment', 'custom_field']
            )
        ) {
            $source = 'featured';
        }

        // Let's make sure that we're getting integer values here
        $size = array_map('absint', $size);
        $size = array_map(function($dimension) {
            return $dimension <= 0 ? 75 : $dimension;
        }, $size);

        $alt = '';
        $classes = ['wpp-thumbnail', 'wpp_' . $source];
        $thumb_url = null;

        // Return image as-is, no need to create a new thumbnail
        if (
            ( 'custom_field' == $source && ! $this->admin_options['tools']['thumbnail']['resize'] )
            || ( 'featured' == $source && 'predefined' == $build )
        ) {
            // Get custom field image URL
            if ( 'custom_field' == $source && ! $this->admin_options['tools']['thumbnail']['resize'] ) {
                $thumb_url = get_post_meta(
                    $post_id,
                    $this->admin_options['tools']['thumbnail']['field'],
                    true
                );

                if ( ! $thumb_url || ! Helper::is_image_url($thumb_url) ) {
                    // Is this an attachment ID instead of an image URL?
                    if ( Helper::is_number($thumb_url) ) {
                        $thumb_url = wp_get_attachment_image_src($thumb_url, 'full');
                        $thumb_url = is_array($thumb_url) ? $thumb_url[0] : null;
                    } else {
                        $thumb_url = null;
                    }
                }
            }
            // Get Post Thumbnail
            else {
                if (
                    current_theme_supports('post-thumbnails')
                    && has_post_thumbnail($post_id)
                ) {
                    // Find corresponding image size
                    $stock_size = null;
                    $images_sizes = $this->get_sizes(null);

                    foreach ( $images_sizes as $name => $attr ) :
                        if (
                            $attr['width'] == $size[0]
                            && $attr['height'] == $size[1]
                            && $attr['crop'] == $crop
                        ) {
                            $stock_size = $name;
                            break;
                        }
                    endforeach;

                    // Couldn't find a matching size so let's go with width/height combo instead 
                    // (this should never happen but better safe than sorry!)
                    if ( null == $stock_size ) {
                        $stock_size = $size;
                    }

                    /**
                     * Filters CSS classes assigned to the thumbnail
                     *
                     * @since   5.0.0
                     * @param   array   CSS classes
                     * @param   int     The post ID
                     * @return  array   The new CSS classes
                     */
                    // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- It is prefixed
                    $classes = apply_filters(
                        'wpp_thumbnail_class_attribute',
                        $classes,
                        $post_id
                    );
                    // phpcs:enable

                    $featured_image = get_the_post_thumbnail(
                        $post_id,
                        $stock_size
                    );

                    if ( strpos($featured_image, 'class="') && is_array($classes) && ! empty($classes) ) {
                        $featured_image = str_replace('class="', 'class="' . esc_attr(implode(' ', $classes)) . ' ', $featured_image);
                    }

                    if ( $this->admin_options['tools']['thumbnail']['lazyload'] && false == strpos($featured_image, 'loading="lazy"') ) {
                        $featured_image = str_replace('src="', 'loading="lazy" src="', $featured_image);
                    }

                    return $featured_image;
                }
            }
        }
        // Build a new thumbnail (if needed) and return it
        else {
            // Uploads folder is present and we can read it
            if ( $this->get_plugin_uploads_dir() && ! $this->is_cache_folder_locked() ) {
                $filename = $post_id . '-' . $source . '-' . $size[0] . 'x' . $size[1];
                $cached = $this->exists($filename);

                // We have a thumbnail already, return it
                if ( $cached ) {
                    $classes[] = 'wpp_cached_thumb';

                    /**
                     * Filters CSS classes assigned to the thumbnail
                     *
                     * @since   5.0.0
                     * @param   array   CSS classes
                     * @param   int     The post ID
                     * @return  array   The new CSS classes
                     */
                    // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound  -- It is prefixed
                    $classes = apply_filters(
                        'wpp_thumbnail_class_attribute',
                        $classes,
                        $post_id
                    );
                    // phpcs:enable

                    /**
                     * Filters ALT attribute assigned to the thumbnail
                     *
                     * @since   5.0.0
                     * @param   string  Original ALT attribute
                     * @param   int     The post ID
                     * @return  string  The new ALT attribute
                     */
                    // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- It is prefixed
                    $alt = apply_filters(
                        'wpp_thumbnail_alt_attribute',
                        $this->get_alt_attribute($post_id, $source),
                        $post_id
                    );
                    // phpcs:enable

                    return $this->render(
                        $post_id,
                        $cached,
                        $size,
                        is_array($classes) ? implode(' ', $classes) : 'wpp-thumbnail wpp_' . $source,
                        is_string($alt) ? $alt : ''
                    );
                }

                $file_path = null;

                if ( 'custom_field' == $source && $this->admin_options['tools']['thumbnail']['resize'] ) {
                    $thumb_url = get_post_meta(
                        $post_id,
                        $this->admin_options['tools']['thumbnail']['field'],
                        true
                    );

                    if ( ! $thumb_url || ! Helper::is_image_url($thumb_url) ) {
                        // Is this an attachment ID instead of an image URL?
                        // If so, try to fetch the image
                        if ( Helper::is_number($thumb_url) ) {
                            $thumb_url = wp_get_attachment_image_src($thumb_url, 'full');
                            $thumb_url = is_array($thumb_url) ? $thumb_url[0] : null;
                        } else {
                            $thumb_url = null;
                        }
                    }

                    if ( $thumb_url && Helper::is_image_url($thumb_url) ) {
                        $file_path = $this->url_to_path($thumb_url, $post_id);
                    }
                } else {
                    $file_meta = $this->get_file_meta($post_id, $source);

                    if ( is_array($file_meta) && isset($file_meta['path']) ) {
                        $alt = isset($file_meta['alt']) ? $file_meta['alt'] : '';
                        $file_path = $file_meta['path'];
                    }
                }

                if ( $file_path ) {
                    $extension = pathinfo($file_path, PATHINFO_EXTENSION);
                    $thumb_url = $this->resize(
                        $file_path,
                        $filename . '.' . $extension,
                        $size,
                        $crop
                    );
                }
            }
            // Uploads folder is missing / can't read it, bail
            else {
                $classes[] = 'wpp_def_no_uploads';
            }
        }

        if ( ! $thumb_url ) {
            $classes[] = 'wpp_def_no_src';
            $thumb_url = $this->get_default_url($post_id);
        }

        /**
         * Filters CSS classes assigned to the thumbnail
         *
         * @since   5.0.0
         * @param   array   CSS classes
         * @param   int     The post ID
         * @return  array   The new CSS classes
         */
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- It is prefixed
        $classes = apply_filters(
            'wpp_thumbnail_class_attribute',
            $classes,
            $post_id
        );
        // phpcs:enable

        /**
         * Filters ALT attribute assigned to the thumbnail
         *
         * @since   5.0.0
         * @param   string  Original ALT attribute
         * @param   int     The post ID
         * @return  string  The new ALT attribute
         */
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- It is prefixed
        $alt = apply_filters(
            'wpp_thumbnail_alt_attribute',
            $this->get_alt_attribute($post_id, $source),
            $post_id
        );
        // phpcs:enable

        return $this->render(
            $post_id,
            $thumb_url,
            $size,
            is_array($classes) ? implode(' ', $classes) : 'wpp-thumbnail wpp_' . $source,
            is_string($alt) ? $alt : ''
        );
    }

    /**
     * Checks whether a given thumbnail exists.
     *
     * @since   5.0.0
     * @access  private
     * @param   string      $filename
     * @return  string|bool Full URL to image
     */
    private function exists(string $filename)
    {
        // Do we have thumbnail already?
        $file = $this->resolve(trailingslashit($this->get_plugin_uploads_dir()['basedir']) . $filename);

        if ( $file && is_file($file) ) {
            $extension = pathinfo($file, PATHINFO_EXTENSION);
            return trailingslashit($this->get_plugin_uploads_dir()['baseurl']) . $filename . '.' . $extension;
        }

        return false;
    }

    /**
     * Resolves filename.
     *
     * @since   5.0.0
     * @access  private
     * @author  Ioan Chiriac
     * @link    https://stackoverflow.com/a/29468093/9131961
     * @param   string      $name
     * @return  string|bool Resolved path, or false if not found
     */
    private function resolve(string $name)
    {
        $info = pathinfo($name);

        // File already contains an extension, return it
        if ( isset($info['extension']) && ! empty($info['extension']) ) {
            return $name;
        }

        $filename = $info['filename'];
        $len = strlen($filename);

        // open the folder
        $dh = opendir($info['dirname']);

        if ( ! $dh ) {
            return false;
        }

        // scan each file in the folder
        while ( ($file = readdir($dh)) !== false ) {
            if ( strncmp($file, $filename, $len) === 0 ) {
                if ( strlen($name) > $len ) {
                    // if name contains a directory part
                    $name = substr($name, 0, strlen($name) - $len) . $file;
                } else {
                    // if the name is at the path root
                    $name = $file;
                }

                closedir($dh);
                return $name;
            }
        }

        // file not found
        closedir($dh);
        return false;
    }

    /**
     * Retrieves local path to image.
     *
     * @since   5.0.0
     * @access  private
     * @param   string          $url
     * @param   integer         $post_ID
     * @return  string|boolean  Path to image, or false if not found
     */
    private function url_to_path(string $url, ?int $post_ID)
    {
        if ( Helper::is_image_url($url) ) {
            $attachment_id = $this->get_attachment_id($url);

            // Image is hosted locally
            if ( $attachment_id ) {
                return get_attached_file($attachment_id);
            }

            // Image hosted elsewhere?
            if ( $post_ID && Helper::is_number($post_ID) ) {
                return $this->fetch_external_image($post_ID, $url);
            }
        }

        return false;
    }

    /**
     * Gets image meta.
     *
     * @since   5.0.0
     * @access  private
     * @param   int         $id       Post ID
     * @param   string      $source   Image source
     * @return  array|bool
     */
    private function get_file_meta(int $id, string $source)
    {
        // get thumbnail path from the Featured Image
        if ( 'featured' == $source ) {
            $thumbnail_id = get_post_thumbnail_id($id);

            if ( $thumbnail_id ) {
                // image path
                return [
                    'path' => get_attached_file($thumbnail_id),
                    'alt' => get_post_meta($thumbnail_id, '_wp_attachment_image_alt', true)
                ];
            }
        }
        // get thumbnail path from first image attachment
        elseif ( 'first_attachment' == $source ) {
            $args = [
                'numberposts' => 1,
                'order' => 'ASC',
                'post_parent' => $id,
                'post_type' => 'attachment',
                'post_mime_type' => 'image'
            ];
            $post_attachments = get_children($args);

            if ( ! empty($post_attachments) ) {
                $first_img = array_shift($post_attachments);

                return [
                    'path' => get_attached_file($first_img->ID),
                    'alt' => get_post_meta($first_img->ID, '_wp_attachment_image_alt', true)
                ];
            }
        }
        // get thumbnail path from post content
        elseif ( 'first_image' == $source ) {
            $content = Helper::get_post_content($id);

            if ( $content ) {
                // at least one image has been found
                if ( preg_match('/<img[^>]+>/i', $content, $img) ) {
                    // get img src attribute from the first image found
                    preg_match('/(src)="([^"]*)"/i', $img[0], $src_attr);

                    if ( isset($src_attr[2]) && ! empty($src_attr[2]) ) {
                        // get img alt attribute from the first image found
                        $alt = '';
                        preg_match('/(alt)="([^"]*)"/i', $img[0], $alt_attr);

                        if ( isset($alt_attr[2]) && ! empty($alt_attr[2]) ) {
                            $alt = $alt_attr[2];
                        }

                        // image from Media Library
                        $attachment_id = $this->get_attachment_id($src_attr[2]);

                        if ( $attachment_id ) {
                            return [
                                'path' => get_attached_file($attachment_id),
                                'alt' => $alt
                            ];
                        } // external image?
                        else {
                            return [
                                'path' => $this->fetch_external_image($id, $src_attr[2]),
                                'alt' => $alt
                            ];
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * Gets image ALT attribute.
     *
     * @since   5.0.0
     * @access  private
     * @param   int         $id       Post ID
     * @param   string      $source   Image source
     * @return  string
     */
    private function get_alt_attribute(int $id, string $source)
    {
        $alt = '';

        // get thumbnail path from the Featured Image
        if ( 'featured' == $source ) {
            $thumbnail_id = get_post_thumbnail_id($id);

            if ( $thumbnail_id ) {
                // image path
                $alt = get_post_meta($thumbnail_id, '_wp_attachment_image_alt', true);
            }
        }
        // get thumbnail path from first image attachment
        elseif ( 'first_attachment' == $source ) {
            $args = [
                'numberposts' => 1,
                'order' => 'ASC',
                'post_parent' => $id,
                'post_type' => 'attachment',
                'post_mime_type' => 'image'
            ];
            $post_attachments = get_children($args);

            if ( ! empty($post_attachments) ) {
                $first_img = array_shift($post_attachments);
                $alt = get_post_meta($first_img->ID, '_wp_attachment_image_alt', true);
            }
        }
        // get thumbnail path from post content
        elseif ( 'first_image' == $source ) {
            $content = Helper::get_post_content($id);

            if ( $content ) {
                // at least one image has been found
                if ( preg_match('/<img[^>]+>/i', $content, $img) ) {
                    // get img alt attribute from the first image found
                    preg_match('/(alt)="([^"]*)"/i', $img[0], $alt_attr);

                    if ( isset($alt_attr[2]) && ! empty($alt_attr[2]) ) {
                        $alt = $alt_attr[2];
                    }
                }
            }
        }

        return $alt;
    }

    /**
     * Get the Attachment ID for a given image URL.
     *
     * @since    3.0.0
     * @access   private
     * @author   Frankie Jarrett
     * @link     http://frankiejarrett.com/get-an-attachment-id-by-url-in-wordpress/
     * @param    string    $url
     * @return   int|null
     */
    private function get_attachment_id(string $url)
    {
        $url = Helper::add_scheme(
            $url,
            is_ssl() ? 'https://' : 'http://'
        );

        // Split the $url into two parts with the wp-content directory as the separator.
        $parse_url  = explode(parse_url(WP_CONTENT_URL, PHP_URL_PATH), $url);

        // Get the host of the current site and the host of the $url, ignoring www.
        $this_host = str_ireplace('www.', '', parse_url(home_url(), PHP_URL_HOST));
        $file_host = str_ireplace('www.', '', parse_url($url, PHP_URL_HOST));

        // Return nothing if there aren't any $url parts or if the current host and $url host do not match.
        if (
            ! isset($parse_url[1]) 
            || empty($parse_url[1]) 
            || ($this_host != $file_host) 
        ) {
            return false;
        }

        // Now we're going to quickly search the DB for any attachment GUID with a partial path match.
        // Example: /uploads/2013/05/test-image.jpg
        global $wpdb;
        $posts_table = "{$wpdb->prefix}posts";

        $attachment = $wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE guid RLIKE %s;", $posts_table, $parse_url[1])); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        if ( ! $attachment ) {
            // Maybe it's a resized image, so try to get the full one
            $parse_url[1] = preg_replace('/-[0-9]{1,4}x[0-9]{1,4}\.(jpg|jpeg|png|gif|bmp)$/i', '.$1', $parse_url[1]);
            $attachment = $wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE guid RLIKE %s;", $posts_table, $parse_url[1])); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        }

        // Returns null if no attachment is found.
        return isset($attachment[0]) ? $attachment[0] : null;
    }

    /**
     * Fetchs external images.
     *
     * @since   2.3.3
     * @access  private
     * @param   int         $id    Post ID.
     * @param   string      $url   Image url.
     * @return  string|bool Image path, or false on failure.
     */
    private function fetch_external_image(int $id, string $url)
    {
        if ( ! Helper::is_image_url($url) ) {
            return false;
        }

        $url = Helper::get_clean_url($url);
        $url_components = Helper::get_url_components_with_path($url);

        if ( false === $url_components ) {
            return false;
        }

        $file_name = "{$id}_" . sanitize_file_name(
            wp_basename($url_components['path'])
        );

        $full_image_path = trailingslashit($this->get_plugin_uploads_dir()['basedir']) . $file_name;

        // File already exists, return path
        if ( file_exists($full_image_path) ) {
            return $full_image_path;
        }

        $url = Helper::add_scheme(
            $url,
            is_ssl() ? 'https://' : 'http://'
        );

        $is_local = defined('WP_ENVIRONMENT_TYPE') && WP_ENVIRONMENT_TYPE === 'local';

        // Check whether the remote file is reachable
        $response = wp_remote_head(
            $url,
            [
                'timeout' => 1.5, // Stop waiting after 1.5 seconds if server stalls
                'user-agent' => 'WordPress/' . get_bloginfo('version'),
                'sslverify' => !$is_local,
                'reject_unsafe_urls' => !$is_local,
            ]
        );

        if (
            ! is_wp_error($response) 
            && in_array(wp_remote_retrieve_response_code($response), [200, 301, 302])
        ) {
            // Verify file size
            $headers = wp_remote_retrieve_headers($response);
            $file_size = isset( $headers['content-length'] ) ? (int) $headers['content-length'] : 0;
            $max_allowed = 5 * 1024 * 1024; // 5 MB

            // File is too big, bail
            if ( $file_size > $max_allowed ) {
                return false;
            }

            require_once ABSPATH . 'wp-admin/includes/file.php';

            if ( ! is_ssl() ) {
                $url = str_replace('https://', 'http://', $url);
            }

            $tmp = download_url($url);

            // File was downloaded successfully
            if ( ! is_wp_error($tmp) ) {
                $is_valid_image = false;

                // Determine image type
                if ( function_exists('exif_imagetype') ) {
                    $image_type = exif_imagetype($tmp);
                } else {
                    $image_type = getimagesize($tmp);
                    $image_type = ( isset($image_type[2]) ) ? $image_type[2] : null;
                }

                if ( in_array($image_type, [IMAGETYPE_GIF, IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_AVIF]) ) {
                    $image_editor = wp_get_image_editor($tmp);

                    if ( ! is_wp_error($image_editor) ) {
                        $dimensions = $image_editor->get_size();

                        if ( $dimensions['width'] && $dimensions['height'] ) {
                            if ( @rename($tmp, $full_image_path) ) {
                                $is_valid_image = true;

                                // Set correct file permissions
                                $stat = stat(dirname($full_image_path));
                                $perms = $stat['mode'] & 0644; 
                                @chmod($full_image_path, $perms);
                            }
                        }
                    }
                }

                if ( ! $is_valid_image ) {
                    wp_delete_file($tmp);
                    return false;
                }

                return $full_image_path;
            }
        }

        return false;
    }

    /**
     * Creates thumbnails.
     *
     * @since   3.0.0
     * @access  private
     * @param   string      $path           Image path
     * @param   string      $filename       Image filename
     * @param   array       $size           Image size
     * @param   bool        $crop           Whether to crop the image or not
     * @return  string|bool Image URL on success, false on error
     */
    private function resize(string $path, string $filename, array $size, bool $crop = true)
    {
        $image = wp_get_image_editor($path);

        // valid image, create thumbnails
        if ( ! is_wp_error($image) ) {
            $original_size = $image->get_size();
            $sizes = [
                '1x' => $size
            ];
            $thumbnail = '';

            /**
             * Hook to enable/disable retina support.
             * @since   5.3.0
             */
            $retina_support = apply_filters('wpp_retina_support', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- It is prefixed

            if ( $retina_support ) {
                // Calculate thumbnail sizes
                foreach( $this->descriptors as $descriptor ) {
                    $new_size_width = floor($descriptor * $size[0]);
                    $new_size_height = floor($descriptor * $size[1]);

                    if (
                        $new_size_width <= $original_size['width']
                        && $new_size_height <= $original_size['height']
                    ) {
                        $sizes[$descriptor . 'x'] = [$new_size_width, $new_size_height];
                    }
                }
            }

            $path_parts = null;

            // Generate thumbnails
            foreach( $sizes as $d => $s ) {
                if ( '1x' == $d ) {
                    $thumbnail = $this->generate_thumbnail($path, $filename, $s, $crop);

                    // Image could not be generated, let's bail early.
                    if ( ! $thumbnail ) {
                        break;
                    }
                } else {
                    if ( ! $path_parts ) {
                        $path_parts = pathinfo($filename);
                    }

                    $filename_with_descriptor = $path_parts['filename'] . "@{$d}." . $path_parts['extension'];
                    $this->generate_thumbnail($path, $filename_with_descriptor, $s, $crop);
                }
            }

            return $thumbnail;
        }

        return false;
    }

    /**
     * Creates image.
     *
     * @since   5.3.0
     * @access  private
     * @param   string      $path           Image path
     * @param   string      $filename       Image filename
     * @param   array       $size           Image size
     * @param   bool        $crop           Whether to crop the image or not
     * @return  string|bool Image URL on success, false on error
     */
    private function generate_thumbnail(string $path, string $filename, array $size, bool $crop = true)
    {
        $image = wp_get_image_editor($path);

        // valid image, create thumbnail
        if ( ! is_wp_error($image) ) {
            /**
             * Hook to change the image compression quality of WPP's thumbnails.
             * @since   4.2.1
             */
            $quality = apply_filters('wpp_thumbnail_compression_quality', null); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- It is prefixed

            if ( $quality && ! ctype_digit( (string) $quality) ) {
                $quality = null; // Fallback to core's default
            }

            $image->set_quality($quality);
            $image->resize($size[0], $size[1], $crop);

            $mime_type = null;

            // .webp thumbnails?
            if (
                'webp' === $this->admin_options['tools']['thumbnail']['format']
                && $image->supports_mime_type('image/webp') // .webp support requires WP 5.8 or higher
            ) {
                $filename = substr($filename, 0, strrpos($filename, '.')) . '.webp';
                $mime_type = 'image/webp';
            }
            // .avif thumbnails?
            elseif (
                'avif' === $this->admin_options['tools']['thumbnail']['format']
                && $image->supports_mime_type('image/avif') // .avif support requires WP 6.5 or higher
            ) {
                $filename = substr($filename, 0, strrpos($filename, '.')) . '.avif';
                $mime_type = 'image/avif';
            }

            $file_path = trailingslashit($this->get_plugin_uploads_dir()['basedir']) . $filename;
            $new_img = $image->save($file_path, $mime_type);

            if ( ! is_wp_error($new_img) ) {
                return trailingslashit($this->get_plugin_uploads_dir()['baseurl']) . $filename;
            }
        }

        return false;
    }

    /**
     * Generates srcset attribute for this image.
     *
     * @since   5.3.0
     * @param   string      $src
     * @return  string
     */
    private function get_srcset(string $src)
    {
        /**
         * Hook to enable/disable retina support.
         * @since   5.3.0
         */
        $retina_support = apply_filters('wpp_retina_support', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- It is prefixed

        if ( ! $retina_support ) {
            return '';
        }

        $path_parts = pathinfo($src);
        $srcset = [$src];

        foreach( $this->descriptors as $descriptor ) {
            $d = "{$descriptor}x";
            $filename = $path_parts['filename'] . "@{$d}." . $path_parts['extension'];

            if ( @file_exists(trailingslashit($this->get_plugin_uploads_dir()['basedir']) . $filename) ) {
                $srcset[] = $path_parts['dirname'] . '/' . $filename . ' ' . $d;
            }
        }

        return ( count($srcset) > 1 ) ? ' srcset="' . implode(', ', $srcset) . '" ' : '';
    }

    /**
     * Render image tag.
     *
     * @since   3.0.0
     * @access  public
     * @param   int         $post_id        The post/page ID
     * @param   string      $src            Image URL
     * @param   array       $dimension      Image's width and height
     * @param   string      $class          CSS class
     * @param   object      $alt            Alternative text
     * @param   string      $error          Error, if the image could not be created
     * @return  string
     */
    public function render(int $post_id, string $src, array $size, string $class, string $alt = '', string $error = '')
    {
        $img_tag = '';

        if ( $error ) {
            $img_tag = '<!-- ' . esc_html($error) . ' --> ';
        }

        // Make sure we use the right protocol
        $src = esc_url(is_ssl() ? str_ireplace('http://', 'https://', $src) : $src);
        // Get srcset, if available
        $srcset = $this->get_srcset($src);

        $src = 'src="' . $src . '"' . $srcset;

        // Lazy Load attribute, if enabled
        $lazyload = ( $this->admin_options['tools']['thumbnail']['lazyload'] ) ? ' loading="lazy"' : '';

        $img_tag .= '<img ' . $src . ' width="' . esc_attr($size[0]) . '" height="' . esc_attr($size[1]) . '" alt="' . esc_attr($alt) . '" class="' . esc_attr($class) . '" decoding="async" ' . $lazyload . ' />';

        return apply_filters('wpp_render_image', $img_tag, $post_id); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- It is prefixed
    }

    /**
     * Gets list of available thumbnails sizes
     *
     * @since   3.2.0
     * @link    http://codex.wordpress.org/Function_Reference/get_intermediate_image_sizes
     * @param   string  $size
     * @return  array|bool
     */
    public function get_sizes(?string $size)
    {
        if ( ! is_array($this->available_sizes) || empty($this->available_sizes) ) {
            global $_wp_additional_image_sizes;

            $this->available_sizes = [];
            $get_intermediate_image_sizes = get_intermediate_image_sizes();

            // Create the full array with sizes and crop info
            foreach( $get_intermediate_image_sizes as $_size ) {
                if ( in_array($_size, ['thumbnail', 'medium', 'large']) ) {
                    $this->available_sizes[$_size]['width'] = get_option($_size . '_size_w');
                    $this->available_sizes[$_size]['height'] = get_option($_size . '_size_h');
                    $this->available_sizes[$_size]['crop'] = (bool) get_option($_size . '_crop');
                } elseif ( isset($_wp_additional_image_sizes[$_size]) ) {
                    $this->available_sizes[$_size] = [
                        'width' => $_wp_additional_image_sizes[$_size]['width'],
                        'height' => $_wp_additional_image_sizes[$_size]['height'],
                        'crop' =>  $_wp_additional_image_sizes[$_size]['crop']
                    ];
                }
            }
        }

        // Get only 1 size if found
        if ( $size ) {
            if ( isset($this->available_sizes[$size]) ) {
                return $this->available_sizes[$size];
            }
            return false;
        }

        return $this->available_sizes;
    }

    /**
     * Returns the URL of the default thumbnail image.
     *
     * @since   5.0.0
     * @param   int|null
     * @return  string
     */
    public function get_default_url(?int $post_ID = null)
    {
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- It is prefixed
        if ( has_filter('wpp_default_thumbnail_url') ) {
            $default_thumbnail_url = apply_filters('wpp_default_thumbnail_url', $this->default_thumbnail, $post_ID);

            if ( $default_thumbnail_url != $this->default_thumbnail && Helper::is_image_url($default_thumbnail_url) ) {
                return $default_thumbnail_url;
            }
        }
        // phpcs:enable

        return $this->default_thumbnail;
    }

    /**
     * Creates the /uploads/wordpress-popular-posts directory.
     *
     * @access  private
     * @since   7.4.5
     */
    private function create_cache_folder()
    {
        $wp_upload_dir = wp_get_upload_dir();

        $this->uploads_dir['basedir'] = $wp_upload_dir['basedir'] . '/wordpress-popular-posts';
        $this->uploads_dir['baseurl'] = $wp_upload_dir['baseurl'] . '/wordpress-popular-posts';

        if ( ! is_dir($this->uploads_dir['basedir']) ) {
            // Couldn't create the folder
            if ( ! wp_mkdir_p($this->uploads_dir['basedir']) ) {
                $this->uploads_dir = [];
                return;
            }
        }
    }

    /**
     * Creates plugin's .htaccess file in /uploads/wordpress-popular-posts.
     *
     * @access  private
     * @since   7.4.5
     */
    private function create_htaccess_file()
    {
        $uploads_dir = $this->get_plugin_uploads_dir();

        // Cache folder is not available
        if ( ! $uploads_dir ) {
            return;
        }

        // Folder doesn't exist or is not writable
        if ( ! is_dir($uploads_dir['basedir']) || ! is_writable($uploads_dir['basedir']) ) {
            return;
        }

        $htaccess_path = $uploads_dir['basedir'] . '/.htaccess';
        $htaccess_content = "# Begin WP Popular Posts\n" .
                        "<FilesMatch \"\.(php|php[0-9]|phtml)$\">\n" .
                        "    # Apache 2.4+\n" .
                        "    <IfModule mod_authz_core.c>\n" .
                        "        Require all denied\n" .
                        "    </IfModule>\n" .
                        "    \n" .
                        "    # Apache 2.2 and older\n" .
                        "    <IfModule !mod_authz_core.c>\n" .
                        "        Order allow,deny\n" .
                        "        Deny from all\n" .
                        "    </IfModule>\n" .
                        "</FilesMatch>\n" .
                        "# End WP Popular Posts\n";

        if ( file_exists($htaccess_path) ) {
            $existing_content = file_get_contents($htaccess_path);

            if ( strpos($existing_content, 'WP Popular Posts') !== false ) {
                return; // File is already configured properly
            }
        }

        @file_put_contents($htaccess_path, $htaccess_content);

        // Set correct file permissions
        $stat = stat(dirname($htaccess_path));
        $perms = $stat['mode'] & 0644;
        @chmod($htaccess_path, $perms);
    }

    /**
     * Checks whether the /uploads/wordpress-popular-posts/ directory
     * is flagged as "locked".
     *
     * @access  private
     * @since   7.4.5
     * @return  boolean
     */
    private function is_cache_folder_locked()
    {
        $uploads_dir = $this->get_plugin_uploads_dir();

        // Folder is not available
        if ( ! isset($uploads_dir['basedir']) || ! is_dir($uploads_dir['basedir']) || ! is_readable($uploads_dir['basedir']) ) {
            return false;
        }

        $lock_file = trailingslashit($uploads_dir['basedir']) . '.wpp_lock';

        if ( file_exists($lock_file) ) {
            $lock_time = @filemtime($lock_file);
            $current_time = time();
            $expiration_time = 15 * MINUTE_IN_SECONDS; // 15 minutes

            // If the file timestamp is valid and fresh, block thumbnail generation
            if ( $lock_time && ($current_time - $lock_time) < $expiration_time ) {
                return true;
            }

            // If it's expired, safely drop the stale lock file
            wp_delete_file($lock_file);
        }

        return false;
    }

    /**
     * Removes all image files from /uploads/wordpress-popular-posts/
     *
     * @since   7.4.5
     * @return  array
     */
    public function clear_cache_folder()
    {
        $uploads_dir = $this->get_plugin_uploads_dir();

        // Folder is not available
        if ( ! isset($uploads_dir['basedir']) || ! is_dir($uploads_dir['basedir']) || ! is_writable($uploads_dir['basedir'])  ) {
            return [
                'status' => 'error',
                'status_code' => 'cache_not_available',
                'message' => esc_html__('Cache folder is not available or has the wrong permissions', 'wordpress-popular-posts')
            ];
        }

        $lock_file = trailingslashit($uploads_dir['basedir']) . '.wpp_lock';
        $expiration_time = 15 * MINUTE_IN_SECONDS;

        // Acquire low-level process handle right away
        $lock_handle = @fopen($lock_file, 'c+');

        if ( ! $lock_handle ) {
            return [
                'status' => 'error',
                'status_code' => 'lock_unavailable',
                'message' => esc_html__('Server Error: Unable to create or open the .wpp_lock file. Check directory permissions.', 'wordpress-popular-posts')
            ];
        }

        // Try to get a non-blocking exclusive lock
        if ( ! flock($lock_handle, LOCK_EX | LOCK_NB) ) {
            fclose($lock_handle);

            // If we failed to get the lock, check if the file is fresh or stale
            if ( file_exists($lock_file) ) {
                $lock_time = @filemtime($lock_file);
                $time_passed = time() - $lock_time;

                if ( $lock_time && $time_passed < $expiration_time ) {
                    $time_left = $expiration_time - $time_passed;
                    $minutes = floor($time_left / 60);
                    $seconds = $time_left % 60;

                    $time_string = ( $minutes > 0 )
                        ? sprintf('%d minutes and %d seconds', $minutes, $seconds)
                        : sprintf('%d seconds', $seconds);

                    return [
                        'status' => 'error',
                        'status_code' => 'lock_active',
                        'message' => sprintf('Process Locked: A cleanup session is active. Please wait %s or perform a manual override.', $time_string)
                    ];
                }
            }

            // If flock failed but the file is older than 15 minutes, return standard locked error
            return [
                'status' => 'error',
                'status_code' => 'already_locked',
                'message' => esc_html__('Another process is already running. Please try again later.', 'wordpress-popular-posts')
            ];
        }

        // Write data to update filemtime on disk and clear filesystem stats cache
        ftruncate($lock_handle, 0);
        fwrite($lock_handle, (string) time());
        fflush($lock_handle);
        clearstatcache(true, $lock_file);

        $batch_size = 100;
        $sliced_files = [];
        $total_files = 0;
        $deleted_count = 0;
        $remaining_count = 0;

        try {
            $iterator = new FilesystemIterator(
                trailingslashit($uploads_dir['basedir']),
                FilesystemIterator::SKIP_DOTS
            );

            $allowed_extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

            foreach ($iterator as $file_info) {
                if ( $file_info->isFile() ) {
                    $filename = $file_info->getFilename();

                    if ( $filename === '.wpp_lock' ) {
                        continue;
                    }

                    $ext = strtolower($file_info->getExtension());

                    if ( in_array($ext, $allowed_extensions, true) ) {
                        $total_files++;

                        if ( count($sliced_files) < $batch_size ) {
                            $sliced_files[] = $file_info->getPathname();
                        }
                    }
                }
            }

            // If no matching files remain, clean up and exit early
            if ( empty($sliced_files) ) {
                flock($lock_handle, LOCK_UN);
                fclose($lock_handle);
                wp_delete_file($lock_file);

                return [
                    'status' => 'success',
                    'deleted' => 0,
                    'remaining' => 0,
                    'message' => esc_html__('Cleanup completed!', 'wordpress-popular-posts')
                ];
            }

            // Delete the current slice
            foreach ($sliced_files as $file) {
                if ( wp_delete_file($file) ) {
                    $deleted_count++;
                }
            }

            $remaining_count = $total_files - $deleted_count;

            // Clean up physical lock file entirely if this was the final batch item
            if ( $remaining_count <= 0 ) {
                flock($lock_handle, LOCK_UN);
                fclose($lock_handle);
                wp_delete_file($lock_file);
            }

            return [
                'status' => 'success',
                'deleted' => $deleted_count,
                'remaining' => $remaining_count,
                'message' => sprintf(
                    /* translators: first number corresponds to the amount of images deleted in the current batch, and the second corresponds to total files left in cache */
                    esc_html__('Batch processed. Deleted %d images. (~%d files left in cache)', 'wordpress-popular-posts'),
                    $deleted_count,
                    $remaining_count
                )
            ];
        } catch (\Throwable $e) {
            return [
                'status' => 'error',
                'status_code' => 'filesystem_error',
                'message' => $e->getMessage()
            ];
        } finally {
            if ( is_resource($lock_handle) ) {
                flock($lock_handle, LOCK_UN);
                fclose($lock_handle);
            }
        }
    }
}
