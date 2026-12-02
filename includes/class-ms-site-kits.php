<?php
/**
 * Multi-page starter sites for WordPress and WooCommerce.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MS_Site_Kits {
	const META = '_ms_site_kit';

	public static function init() {
		add_action( 'admin_post_ms_create_site_kit', array( __CLASS__, 'create' ) );
	}

	public static function render_card() {
		$kits = self::kits();
		?>
		<div class="card" style="max-width:820px">
			<h2>Prebuilt multi-page websites</h2>
			<p>Build a complete starter storefront with coordinated pages, a product catalog, categories, navigation and WooCommerce cart, checkout and account pages. Existing products and pages are kept.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ms_create_site_kit">
				<?php wp_nonce_field( 'ms_create_site_kit' ); ?>
				<p><label for="ms-site-kit"><strong>Choose a website style</strong></label><br>
				<select id="ms-site-kit" name="kit" style="min-width:300px">
				<?php foreach ( $kits as $id => $kit ) : ?>
					<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $kit['name'] ); ?></option>
				<?php endforeach; ?>
				</select></p>
				<p><input type="hidden" name="set_home" value="0"><label><input type="checkbox" name="set_home" value="1" checked> Set the new Home page as my site's front page</label><br><span class="description">Checked by default for automatic setup. Uncheck to keep the current homepage.</span></p>
				<p><label><input type="checkbox" name="make_menu" value="1" checked> Create and connect a navigation menu for the new pages</label><br><span class="description">Assigns the theme's primary menu location to this kit. Your previous menu remains saved in Appearance → Menus.</span></p>
				<?php if ( class_exists( 'WooCommerce' ) ) : ?>
				<p><label><input type="checkbox" name="sample_products" value="1" checked> Add 4 editable sample products as drafts, with matching categories</label><br><span class="description">Drafts are not visible to shoppers until you add real images, descriptions and prices, then publish them. Existing products are not changed.</span></p>
				<p class="description">The kit switches WooCommerce's Shop, Cart, Checkout and My Account assignments to its new pages; your previous pages remain intact. Review payment methods, shipping, taxes, store contact details and policies before taking orders. Existing gateway credentials and tax settings are left as they are.</p>
				<?php else : ?>
				<p class="description">WooCommerce is not active. This creates the WordPress pages first; activate WooCommerce to connect products, categories, cart, checkout and customer accounts. <a href="<?php echo esc_url( admin_url( 'plugin-install.php?tab=search&type=term&s=WooCommerce' ) ); ?>">Find WooCommerce</a></p>
				<?php endif; ?>
				<p><button type="submit" class="button button-primary button-hero">Create this multi-page site</button></p>
			</form>
		</div>
		<?php
	}

	public static function create() {
		if ( ! current_user_can( MS_CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to create a site kit.', 'motion-studio' ) );
		}
		check_admin_referer( 'ms_create_site_kit' );
		$id   = isset( $_POST['kit'] ) ? sanitize_key( wp_unslash( $_POST['kit'] ) ) : '';
		$kits = self::kits();
		if ( ! isset( $kits[ $id ] ) ) {
			self::back( 'Choose one of the available site styles.' );
		}
		$kit = $kits[ $id ];
		if ( class_exists( 'WooCommerce' ) ) {
			$kit['pages']['cart'] = array( 'title' => 'Cart', 'intro' => 'Review the items in your shopping cart.' );
			$kit['pages']['checkout'] = array( 'title' => 'Checkout', 'intro' => 'Complete your order securely.' );
			$kit['pages']['myaccount'] = array( 'title' => 'My Account', 'intro' => 'View your orders and manage your account.' );
		}
		$created = array();
		$new_pages = array();
		$categories = array();
		if ( class_exists( 'WooCommerce' ) ) {
			foreach ( $kit['categories'] as $name ) {
				$term = term_exists( $name, 'product_cat' );
				if ( ! $term ) {
					$term = wp_insert_term( $name, 'product_cat' );
				}
				if ( ! is_wp_error( $term ) ) {
					$categories[] = (int) ( is_array( $term ) ? $term['term_id'] : $term );
				}
			}
		}
		foreach ( $kit['pages'] as $key => $page ) {
			$slug = sanitize_title( $id . '-' . $key );
			$existing = get_page_by_path( $slug, OBJECT, 'page' );
			if ( $existing && $id === get_post_meta( $existing->ID, self::META, true ) ) {
				$created[ $key ] = (int) $existing->ID;
				continue;
			}
			$post_id = wp_insert_post( array(
				'post_type' => 'page',
				'post_status' => 'publish',
				'post_title' => $page['title'],
				'post_name' => $existing ? wp_unique_post_slug( $slug, 0, 'publish', 'page', 0 ) : $slug,
				'post_content' => '',
				'menu_order' => count( $created ),
			), true );
			if ( is_wp_error( $post_id ) ) {
				self::back( 'Site creation stopped: ' . $post_id->get_error_message() . ' Created pages were kept.' );
			}
			update_post_meta( $post_id, self::META, $id );
			$created[ $key ] = (int) $post_id;
			$new_pages[ $key ] = true;
		}
		// Generate page content after all pages exist so internal links use real permalinks.
		foreach ( $kit['pages'] as $key => $page ) {
			if ( empty( $new_pages[ $key ] ) ) {
				continue; // Never overwrite copy edited on an earlier run of this kit.
			}
			$updated = wp_update_post( array(
				'ID' => $created[ $key ],
				'post_content' => self::page_content( $key, $page, $kit, $id, $created ),
			), true );
			if ( is_wp_error( $updated ) ) {
				self::back( 'A page was created but its content could not be linked: ' . $updated->get_error_message() );
			}
		}

		if ( class_exists( 'WooCommerce' ) ) {
			$wc_page_options = array(
				'shop' => 'woocommerce_shop_page_id',
				'cart' => 'woocommerce_cart_page_id',
				'checkout' => 'woocommerce_checkout_page_id',
				'myaccount' => 'woocommerce_myaccount_page_id',
			);
			foreach ( $wc_page_options as $key => $option ) {
				if ( isset( $created[ $key ] ) ) {
					update_option( $option, (int) $created[ $key ] );
				}
			}
			if ( ! empty( $_POST['sample_products'] ) ) {
				self::create_sample_products( $kit, $categories );
			}
		}

		$menu_id = 0;
		if ( ! empty( $_POST['make_menu'] ) ) {
			$menu_id = self::create_menu( $kit, $created );
		}
		if ( ! empty( $_POST['set_home'] ) && isset( $created['home'] ) ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $created['home'] );
		}

		$home = isset( $created['home'] ) ? get_permalink( $created['home'] ) : admin_url( 'admin.php?page=motion-studio' );
		$message = sprintf( '%s site created with %d pages.', $kit['name'], count( $created ) );
		if ( class_exists( 'WooCommerce' ) ) {
			$message .= ' WooCommerce Shop, Cart, Checkout and My Account pages are connected.';
		}
		if ( ! $menu_id && ! empty( $_POST['make_menu'] ) ) {
			$message .= ' The pages were created, but no navigation menu could be made.';
		} elseif ( $menu_id && ! in_array( (int) $menu_id, array_map( 'intval', (array) get_nav_menu_locations() ), true ) ) {
			$message .= ' A menu was created, but this theme has no registered menu location; the page links are still included on the generated pages.';
		}
		set_transient( 'ms_notice_' . get_current_user_id(), $message, 60 );
		wp_safe_redirect( add_query_arg( 'page', 'motion-studio', admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function back( $message ) {
		set_transient( 'ms_notice_' . get_current_user_id(), $message, 60 );
		wp_safe_redirect( add_query_arg( 'page', 'motion-studio', admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function page_content( $key, $page, $kit, $id, $pages ) {
		$home = self::kit_page_url( $pages, 'home', $id );
		$shop = self::kit_page_url( $pages, 'shop', $id );
		$about = self::kit_page_url( $pages, 'about', $id );
		$contact = self::kit_page_url( $pages, 'contact', $id );
		$faq = self::kit_page_url( $pages, 'faq', $id );
		$shipping = self::kit_page_url( $pages, 'shipping', $id );
		$returns = self::kit_page_url( $pages, 'returns', $id );
		$intro = esc_html( $page['intro'] );
		$brand = esc_html( get_bloginfo( 'name' ) );
		$shop_link = '<a class="ms-kit-button" href="' . esc_url( $shop ) . '">Browse the shop</a>';
		$nav = '<nav class="ms-kit-links" aria-label="Store links"><a href="' . esc_url( $about ) . '">About</a><a href="' . esc_url( $faq ) . '">FAQs</a><a href="' . esc_url( $shipping ) . '">Shipping</a><a href="' . esc_url( $returns ) . '">Returns</a><a href="' . esc_url( $contact ) . '">Contact</a>';
		if ( class_exists( 'WooCommerce' ) ) {
			$nav .= '<a href="' . esc_url( self::kit_page_url( $pages, 'cart', $id ) ) . '">Cart</a><a href="' . esc_url( self::kit_page_url( $pages, 'checkout', $id ) ) . '">Checkout</a><a href="' . esc_url( self::kit_page_url( $pages, 'myaccount', $id ) ) . '">My account</a>';
		}
		$nav .= '<a href="' . esc_url( $home ) . '">Home</a></nav>';
		$style = '<style>.ms-kit{max-width:1200px;margin:0 auto;padding:clamp(24px,5vw,64px) 22px;color:#17202a;font:16px/1.65 system-ui,-apple-system,"Segoe UI",sans-serif}.ms-kit-hero{background:' . esc_attr( $kit['color'] ) . ';color:#fff;padding:clamp(32px,7vw,88px);border-radius:16px}.ms-kit h1{font-size:clamp(34px,5vw,58px);line-height:1.1;margin:0 0 16px}.ms-kit h2{font-size:clamp(24px,3vw,34px);line-height:1.2}.ms-kit p{max-width:760px}.ms-kit-button{display:inline-block;background:#ffd814;color:#111;padding:12px 22px;border-radius:7px;text-decoration:none;font-weight:700;margin-top:14px}.ms-kit-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin:28px 0}.ms-kit-card{display:block;background:#fff;border:1px solid #d5d9d9;border-radius:12px;padding:22px;color:inherit;text-decoration:none;box-shadow:0 2px 5px #0000000c}.ms-kit-card:hover{box-shadow:0 5px 18px #00000018}.ms-kit-links{display:flex;flex-wrap:wrap;gap:14px;border-top:1px solid #ddd;margin-top:36px;padding-top:20px}.ms-kit-links a{color:#245b7a}.ms-kit-notice{background:#f6f8fa;border-radius:10px;padding:18px}.ms-kit ul{padding-left:22px}@media(max-width:600px){.ms-kit-hero{border-radius:10px}}</style>';
		if ( 'home' === $key ) {
			return $style . '<main class="ms-kit"><section class="ms-kit-hero"><p>WELCOME TO ' . strtoupper( $brand ) . '</p><h1>' . esc_html( $kit['headline'] ) . '</h1><p>' . $intro . '</p>' . $shop_link . '</section><section><h2>Shop by category</h2><div class="ms-kit-grid">' . self::category_cards( $kit, $pages ) . '</div></section><section><h2>Featured products</h2>' . self::shop_shortcode( 4 ) . '</section><section class="ms-kit-notice"><h2>Shopping made simple</h2><p>Browse the catalog, check product details, and reach our store information pages whenever you need help.</p>' . $shop_link . '</section>' . $nav . '</main>';
		}
		if ( 'shop' === $key ) {
			return $style . '<main class="ms-kit"><h1>Shop ' . $brand . '</h1><p>' . $intro . '</p>' . self::shop_shortcode( 12 ) . $nav . '</main>';
		}
		if ( 'cart' === $key ) {
			return $style . '<main class="ms-kit"><h1>Your shopping cart</h1>[woocommerce_cart]' . $nav . '</main>';
		}
		if ( 'checkout' === $key ) {
			return $style . '<main class="ms-kit"><h1>Checkout</h1>[woocommerce_checkout]' . $nav . '</main>';
		}
		if ( 'myaccount' === $key ) {
			return $style . '<main class="ms-kit"><h1>My account</h1>[woocommerce_my_account]' . $nav . '</main>';
		}
		if ( 'about' === $key ) {
			return $style . '<main class="ms-kit"><h1>About ' . $brand . '</h1><p>' . $intro . '</p><div class="ms-kit-grid"><div class="ms-kit-card"><h2>Our store</h2><p>We bring our product collection together in one convenient place.</p></div><div class="ms-kit-card"><h2>Our approach</h2><p>Clear product information and straightforward shopping from browsing to checkout.</p></div><div class="ms-kit-card"><h2>Need help?</h2><p>Visit our help pages or contact the store team for assistance.</p><a href="' . esc_url( $contact ) . '">Contact us</a></div></div>' . $nav . '</main>';
		}
		if ( 'contact' === $key ) {
			return $style . '<main class="ms-kit"><h1>Contact us</h1><p>' . $intro . '</p><div class="ms-kit-notice"><h2>Store support</h2><p>Add your business email, phone number, and support hours here before publishing this page to customers.</p><p><strong>Email:</strong> Add your support email in the WordPress page editor.</p></div>' . $nav . '</main>';
		}
		$sections = array(
			'faq' => array( 'Frequently asked questions', 'How do I place an order?', 'Browse the shop, add products to your cart, and follow the checkout steps provided by the store.', 'Where can I find my order details?', 'Use the My Account page if it is configured, or contact the store team for help.' ),
			'shipping' => array( 'Shipping information', 'When will my order arrive?', 'Add your processing times, delivery regions, shipping options, and estimated delivery windows here.', 'How can I track an order?', 'Add your tracking instructions or the contact route customers should use.' ),
			'returns' => array( 'Returns and refunds', 'How do returns work?', 'Add your return window, eligibility requirements, and step-by-step return instructions here.', 'How are refunds handled?', 'Explain how approved refunds are issued and how customers can request help.' ),
		);
		$data = $sections[ $key ];
		return $style . '<main class="ms-kit"><h1>' . esc_html( $data[0] ) . '</h1><p>' . $intro . '</p><div class="ms-kit-card"><h2>' . esc_html( $data[1] ) . '</h2><p>' . esc_html( $data[2] ) . '</p></div><div class="ms-kit-card"><h2>' . esc_html( $data[3] ) . '</h2><p>' . esc_html( $data[4] ) . '</p></div><p class="ms-kit-notice">Review and complete this store information before publishing customer-facing policies.</p>' . $nav . '</main>';
	}

	private static function kit_page_url( $pages, $key, $kit_id ) {
		if ( isset( $pages[ $key ] ) ) {
			$url = get_permalink( (int) $pages[ $key ] );
			if ( $url ) { return $url; }
		}
		$page = get_page_by_path( sanitize_title( $kit_id . '-' . $key ), OBJECT, 'page' );
		if ( $page ) { return get_permalink( $page ); }
		return home_url( '/' . sanitize_title( $kit_id . '-' . $key ) . '/' );
	}

	private static function shop_shortcode( $count ) {
		if ( class_exists( 'WooCommerce' ) ) {
			return '[products limit="' . absint( $count ) . '" columns="4" orderby="popularity"]';
		}
		return '<div class="ms-kit-notice">Activate WooCommerce and add products to display a live shop here.</div>';
	}

	private static function category_cards( $kit, $pages ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$out = '';
			foreach ( $kit['categories'] as $name ) {
				$out .= '<div class="ms-kit-card"><h3>' . esc_html( $name ) . '</h3><p>Explore our ' . esc_html( strtolower( $name ) ) . ' collection.</p></div>';
			}
			return $out;
		}
		$out = '';
		foreach ( $kit['categories'] as $name ) {
			$term = get_term_by( 'name', $name, 'product_cat' );
			$url = $term && ! is_wp_error( $term ) ? get_term_link( $term ) : self::kit_page_url( $pages, 'shop', $kit['id'] );
			$out .= '<a class="ms-kit-card" href="' . esc_url( $url ) . '"><h3>' . esc_html( $name ) . '</h3><p>Explore the collection</p></a>';
		}
		return $out;
	}

	private static function create_menu( $kit, $pages ) {
		$menu_name = $kit['name'] . ' Store Navigation';
		$menu = wp_get_nav_menu_object( $menu_name );
		$menu_id = $menu ? (int) $menu->term_id : wp_create_nav_menu( $menu_name );
		if ( is_wp_error( $menu_id ) ) {
			return 0;
		}
		$labels = array( 'home' => 'Home', 'shop' => 'Shop', 'about' => 'About', 'faq' => 'FAQs', 'shipping' => 'Shipping', 'returns' => 'Returns', 'contact' => 'Contact', 'cart' => 'Cart', 'checkout' => 'Checkout', 'myaccount' => 'My Account' );
		foreach ( $labels as $key => $label ) {
			if ( empty( $pages[ $key ] ) ) {
				continue;
			}
			$exists = wp_get_nav_menu_items( $menu_id );
			$already = false;
			foreach ( (array) $exists as $item ) {
				if ( (int) $item->object_id === (int) $pages[ $key ] && 'page' === $item->object ) { $already = true; break; }
			}
			if ( ! $already ) {
				wp_update_nav_menu_item( $menu_id, 0, array( 'menu-item-title' => $label, 'menu-item-object' => 'page', 'menu-item-object-id' => (int) $pages[ $key ], 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
			}
		}
		$locations = get_registered_nav_menus();
		$assigned = (array) get_nav_menu_locations();
		if ( $locations ) {
			$location_names = array_keys( $locations );
			$location = '';
			foreach ( array( 'primary', 'main', 'header' ) as $preferred ) {
				foreach ( $location_names as $candidate ) {
					if ( false !== stripos( $candidate, $preferred ) ) { $location = $candidate; break 2; }
				}
			}
			if ( '' === $location ) { $location = reset( $location_names ); }
			if ( $location ) {
				$assigned[ $location ] = (int) $menu_id;
				set_theme_mod( 'nav_menu_locations', $assigned );
			}
		}
		return (int) $menu_id;
	}

	private static function create_sample_products( $kit, $category_ids ) {
		$names = array_slice( $kit['categories'], 0, 4 );
		foreach ( $names as $index => $category ) {
			$title = $kit['product_prefix'] . ' ' . $category;
			$exists = get_page_by_title( $title, OBJECT, 'product' );
			if ( $exists ) { continue; }
			$product_id = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'draft', 'post_title' => $title, 'post_content' => 'Add the real product description, image, price, and inventory before publishing.' ), true );
			if ( ! is_wp_error( $product_id ) ) {
				wp_set_object_terms( $product_id, 'simple', 'product_type' );
				if ( isset( $category_ids[ $index ] ) ) { wp_set_object_terms( $product_id, array( $category_ids[ $index ] ), 'product_cat' ); }
			}
		}
	}

	private static function kits() {
		$common = array(
			'home' => array( 'title' => 'Home', 'intro' => 'Discover the collection, browse popular categories, and find the right products for you.' ),
			'shop' => array( 'title' => 'Shop', 'intro' => 'Explore the full product catalog and find something you will love.' ),
			'about' => array( 'title' => 'About', 'intro' => 'Learn about the store and the shopping experience we aim to provide.' ),
			'contact' => array( 'title' => 'Contact', 'intro' => 'We are here to help. Add your support details below so customers know how to reach you.' ),
			'faq' => array( 'title' => 'FAQs', 'intro' => 'Helpful answers for common shopping questions.' ),
			'shipping' => array( 'title' => 'Shipping', 'intro' => 'Review delivery information and add your store’s confirmed shipping details.' ),
			'returns' => array( 'title' => 'Returns', 'intro' => 'Review the store’s return and refund process before placing an order.' ),
		);
		$kits = array(
			'gaming' => array( 'name' => 'Gaming Store', 'id' => 'gaming', 'headline' => 'Level up your setup', 'color' => '#182b45', 'product_prefix' => 'New', 'categories' => array( 'Gaming PCs', 'Gaming Laptops', 'Keyboards', 'Headsets' ), 'pages' => $common ),
			'electronics' => array( 'name' => 'Electronics Store', 'id' => 'electronics', 'headline' => 'Technology for every day', 'color' => '#173c56', 'product_prefix' => 'Featured', 'categories' => array( 'Computers', 'Audio', 'Accessories', 'Smart Home' ), 'pages' => $common ),
			'fashion' => array( 'name' => 'Fashion Store', 'id' => 'fashion', 'headline' => 'Find your everyday style', 'color' => '#59354b', 'product_prefix' => 'Collection', 'categories' => array( 'Clothing', 'Shoes', 'Bags', 'Accessories' ), 'pages' => $common ),
			'beauty' => array( 'name' => 'Beauty Store', 'id' => 'beauty', 'headline' => 'Make space for self care', 'color' => '#70465f', 'product_prefix' => 'Featured', 'categories' => array( 'Skincare', 'Makeup', 'Haircare', 'Fragrance' ), 'pages' => $common ),
		);
		return $kits;
	}
}
