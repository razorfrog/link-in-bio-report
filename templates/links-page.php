<?php
/**
 * A links page on its own: the page content only, without the theme's header,
 * footer or page title. The theme's styles still load through wp_head().
 *
 * Used when "Show the links pages on their own" is on in Settings → Link in Bio Report.
 *
 * @package Link_In_Bio_Report
 */

defined( 'ABSPATH' ) || exit;

// Render the content before wp_head() so block themes print the styles it needs in the head.
$link_in_bio_report_content = '';
while ( have_posts() ) {
	the_post();
	ob_start();
	the_content();
	$link_in_bio_report_content .= ob_get_clean();
}
rewind_posts();

wp_register_style( 'link-in-bio-report-page', false, array(), Link_In_Bio_Report::VERSION );
wp_enqueue_style( 'link-in-bio-report-page' );
wp_add_inline_style( 'link-in-bio-report-page', '.link-in-bio-report-page{box-sizing:border-box;max-width:560px;margin:0 auto;padding:48px 20px}' );
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'link-in-bio-report' ); ?>>
<?php wp_body_open(); ?>
<main class="link-in-bio-report-page">
	<?php echo $link_in_bio_report_content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Page content, already filtered by the_content. ?>
</main>
<?php wp_footer(); ?>
</body>
</html>
