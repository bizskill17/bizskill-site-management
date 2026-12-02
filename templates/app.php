<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
<?php
$bsm_favicon_logo = '';
global $wpdb;
$bsm_favicon_table = $wpdb->prefix . 'bsm_company_settings';
$bsm_favicon_logo = trim((string) $wpdb->get_var("SELECT logo_url FROM {$bsm_favicon_table} ORDER BY id DESC LIMIT 1"));
if ($bsm_favicon_logo !== ''):
?>
<link rel="icon" href="<?php echo esc_url($bsm_favicon_logo); ?>">
<?php endif; ?>
</head>
<body class="bsm-blank-body">
<?php while (have_posts()) : the_post(); the_content(); endwhile; ?>
<?php wp_footer(); ?>
</body>
</html>
