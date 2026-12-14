<?php
/**
 * Composition root.
 *
 * @package sw-sliderman
 */

declare(strict_types=1);

namespace SW\Slider;

use SW\Slider\Admin\AdminPage;
use SW\Slider\Admin\DataSettings;
use SW\Slider\Admin\DraftPreview;
use SW\Slider\Application\SliderService;
use SW\Slider\Domain\DocumentValidator;
use SW\Slider\Fonts\DownloadPolicy;
use SW\Slider\Fonts\FontCatalog;
use SW\Slider\Fonts\CatalogUpdater;
use SW\Slider\Infrastructure\EffectRegistry;
use SW\Slider\Infrastructure\WpArtifactGuard;
use SW\Slider\Infrastructure\WpFontJobs;
use SW\Slider\Integration\The7;
use SW\Slider\Infrastructure\UploadPaths;
use SW\Slider\Rest\FontManagementController;
use SW\Slider\Fonts\FontFaceParser;
use SW\Slider\Fonts\FontInstaller;
use SW\Slider\Fonts\FontLibrary;
use SW\Slider\Fonts\GoogleFontsProvider;
use SW\Slider\Fonts\UploadsFontStorage;
use SW\Slider\Fonts\WpFontRepository;
use SW\Slider\Fonts\WpHttpClient;
use SW\Slider\Infrastructure\ArtifactCleanup;
use SW\Slider\Infrastructure\Lifecycle;
use SW\Slider\Infrastructure\SliderWriteScope;
use SW\Slider\Infrastructure\PostTypes;
use SW\Slider\Infrastructure\Translations;
use SW\Slider\Infrastructure\UploadsArtifactStore;
use SW\Slider\Infrastructure\WpResourceChecker;
use SW\Slider\Infrastructure\WpSliderRepository;
use SW\Slider\Infrastructure\WpSystemPorts;
use SW\Slider\Rendering\PublishedSliders;
use SW\Slider\Rendering\Assets;
use SW\Slider\Rendering\Block;
use SW\Slider\Rendering\CssArtifactBuilder;
use SW\Slider\Rendering\Shortcode;
use SW\Slider\Rendering\SliderRenderer;
use SW\Slider\Rest\FontController;
use SW\Slider\Rest\SliderController;
use SW\Slider\Rest\PackageController;
use SW\Slider\Rest\TemplateController;
use SW\Slider\ImportExport\PackageExporter;
use SW\Slider\ImportExport\PackageImporter;
use SW\Slider\ImportExport\PrivateWorkspace;
use SW\Slider\Infrastructure\WpPackageJobs;

/**
 * Wires the concrete implementations and registers all hooks in one place (CODE-STYLE 3.1/5).
 */
final class Plugin {

	/** Option that blocks every outbound font connection (PLAN.md 8.1 offline mode). */
	public const OFFLINE_OPTION = 'sws_fonts_offline';

	public function boot(): void {
		global $wpdb;

		\SW\Slider\Infrastructure\Updates\UpdateProvider::init();

		$offline         = (bool) get_option( self::OFFLINE_OPTION, false );
		$template        = (string) file_get_contents( SWS_DIR . 'schemas/defaults/new-slider.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled local file.
		$system          = new WpSystemPorts();
		$sliders         = new WpSliderRepository( $wpdb );
		$font_repo       = new WpFontRepository();
		$font_storage    = new UploadsFontStorage();
		$catalog         = new FontCatalog(
			SWS_DIR . 'fonts/catalog.json',
			static function (): ?string {
				$relative = get_option( CatalogUpdater::OPTION );
				return is_string( $relative ) && preg_match( '#^fonts/catalog-[a-f0-9]{24}\.json$#D', $relative ) ? UploadPaths::path( $relative ) : null;
			}
		);
		$policy          = new DownloadPolicy( \SW\Slider\Fonts\WpDnsResolver::resolve( ... ) );
		$provider        = new GoogleFontsProvider( new WpHttpClient(), $policy, new FontFaceParser() );
		$current_offline = static function () use ( $wpdb ): bool {
			return '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::OFFLINE_OPTION ) );
		};
		$installer       = new FontInstaller( $catalog, $provider, $font_repo, $font_storage, static fn (): string => $system->now_gmt(), $current_offline );
		$library         = new FontLibrary( $font_repo, $font_storage, static fn (): iterable => $sliders->all_documents(), static fn ( \Closure $operation ): mixed => \SW\Slider\Infrastructure\ResourceGuard::run( $wpdb, $operation ) );
		$guard           = new WpArtifactGuard( $wpdb );
		$effects         = new EffectRegistry( SWS_DIR, SWS_URL, SWS_VERSION );
		$validator       = new DocumentValidator( $effects );
		$service         = new SliderService(
			$sliders,
			$validator,
			new WpResourceChecker( $font_repo, $font_storage ),
			new UploadsArtifactStore(),
			new CssArtifactBuilder(),
			$system,
			$template,
			new \SW\Slider\Domain\DocumentMigrator(),
			$guard
		);
		$public          = new PublishedSliders( $sliders, $validator );
		$assets          = new Assets( $font_repo, SWS_URL, SWS_DIR, SWS_VERSION, $effects );

		( new Translations( SWS_DIR . 'languages' ) )->register();
		( new Lifecycle() )->register();
		( new ArtifactCleanup( $wpdb, new WpArtifactGuard( $wpdb, 0 ) ) )->register();
		( new PostTypes() )->register();
		( new SliderWriteScope() )->register();
		$public->register();
		$assets->register();
		$renderer = new SliderRenderer( $public, $assets, $effects );
		$renderer->register();
		( new Shortcode( $renderer ) )->register();
		( new Block( $renderer, SWS_DIR ) )->register();
		( new The7( $sliders, $renderer ) )->register();
		( new DraftPreview( $service, $renderer ) )->register();
		( new SliderController( $service ) )->register();
		$package_workspace = static fn (): PrivateWorkspace => new PrivateWorkspace( sys_get_temp_dir() );
		$package_importer  = new PackageImporter( $service, $validator, $installer, $font_repo, $font_storage, SWS_VERSION );
		$package_jobs      = new WpPackageJobs( $package_importer, $package_workspace );
		$package_jobs->register();
		( new PackageController(
			new PackageExporter( $service, $font_repo, $font_storage, SWS_VERSION ),
			$package_importer,
			$package_jobs,
			$package_workspace
		) )->register();
		( new TemplateController( $package_importer, $package_workspace, SWS_DIR . 'templates' ) )->register();
		( new FontController( $catalog, $installer, $library, $offline ) )->register();
		$jobs = new WpFontJobs( $installer, new CatalogUpdater( $catalog, $installer ), $font_repo, $current_offline );
		$jobs->register();
		( new FontManagementController( $catalog, $installer, $jobs, $current_offline ) )->register();
		if ( is_admin() ) {
			( new AdminPage( $font_repo, SWS_URL, SWS_DIR, SWS_VERSION, $offline, $effects ) )->register();
			( new DataSettings() )->register();
		}
	}
}
