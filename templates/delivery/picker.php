<?php
/**
 * Classic checkout delivery / pickup picker. Re-rendered as the `.pagapress-delivery` fragment on update_order_review.
 *
 * Override: yourtheme/pagapress/delivery/picker.php
 *
 * @var string $type           'delivery' | 'pickup'.
 * @var bool   $pickup         Pickup context.
 * @var array  $locations      [ ['id','name','address','checked'] ].
 * @var bool   $needs_location No location chosen yet.
 * @var array  $groups         Week groups: [ ['label','dates'=>[ ['date','weekday','day','long','checked','slots'] ]] ].
 * @var array  $dates          Flat list of dates (same items as in groups).
 * @var string $selected_date  Selected date or ''.
 * @var bool   $uses_slots     Time slots in use.
 * @var bool   $date_required  Date required.
 * @var bool   $slot_required  Slot required.
 * @var string $picker         'chips' | 'native'.
 * @var string $min            First available date.
 * @var string $max            Last available date.
 * @var string $title          Section title.
 * @var string $why            Why the first date is later than usual, or ''.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
/* phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template scope: included inside PagaPress\Templates::render(), not global. */

$req = '<abbr class="required" title="' . esc_attr__( 'required', 'paga' ) . '">*</abbr>';

$render_slots = static function ( array $d, bool $active ) use ( $pickup, $slot_required, $req ) {
	?>
	<fieldset class="pagapress-delivery__group pagapress-delivery__slots" data-date="<?php echo esc_attr( $d['date'] ); ?>"<?php echo $active ? '' : ' hidden disabled'; ?>>
		<legend class="pagapress-delivery__legend">
			<?php
			echo esc_html(
				sprintf(
					$pickup ? /* translators: %s: long date. */ __( 'Pickup time on %s', 'paga' ) : /* translators: %s: long date. */ __( 'Delivery time on %s', 'paga' ),
					$d['long']
				)
			);
			echo $slot_required ? ' ' . $req : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup.
			?>
		</legend>
		<?php if ( ! $d['slots'] ) : ?>
			<p class="pagapress-delivery__empty"><?php esc_html_e( 'No times are left on this date. Please choose another date.', 'paga' ); ?></p>
		<?php else : ?>
			<div class="pagapress-delivery__options">
				<?php if ( ! $slot_required ) : ?>
					<label class="pagapress-delivery__option pagapress-delivery__slot">
						<input type="radio" name="pagapress_delivery_slot" value="" data-fee="0" <?php checked( ! array_filter( array_column( $d['slots'], 'checked' ) ) ); ?> />
						<span class="pagapress-delivery__slot-label"><?php esc_html_e( 'Any time', 'paga' ); ?></span>
					</label>
				<?php endif; ?>
				<?php foreach ( $d['slots'] as $slot ) : ?>
					<?php $sid = 'pagapress-delivery-slot-' . $d['date'] . '-' . $slot['id']; ?>
					<label class="pagapress-delivery__option pagapress-delivery__slot" for="<?php echo esc_attr( $sid ); ?>">
						<input type="radio" id="<?php echo esc_attr( $sid ); ?>" name="pagapress_delivery_slot" value="<?php echo esc_attr( $slot['id'] ); ?>" data-fee="<?php echo esc_attr( (string) $slot['fee'] ); ?>" <?php checked( $slot['checked'] ); ?> />
						<span class="pagapress-delivery__slot-label"><?php echo esc_html( $slot['label'] ); ?></span>
						<?php if ( $slot['remaining'] || $slot['fee_text'] ) : ?>
							<span class="pagapress-delivery__slot-meta">
								<?php if ( $slot['remaining'] ) : ?>
									<span class="pagapress-delivery__left"><?php echo esc_html( $slot['remaining'] ); ?></span>
								<?php endif; ?>
								<?php if ( $slot['fee_text'] ) : ?>
									<span class="pagapress-delivery__fee"><?php echo esc_html( $slot['fee_text'] ); ?></span>
								<?php endif; ?>
							</span>
						<?php endif; ?>
					</label>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	</fieldset>
	<?php
};
?>
<div class="pagapress-delivery" id="pagapress-delivery" data-type="<?php echo esc_attr( $type ); ?>" data-picker="<?php echo esc_attr( $picker ); ?>">
	<input type="hidden" name="pagapress_delivery_present" value="1" />
	<h3 class="pagapress-delivery__title"><?php echo esc_html( $title ); ?></h3>

	<?php if ( $pickup ) : ?>
		<fieldset class="pagapress-delivery__group pagapress-delivery__locations">
			<legend class="pagapress-delivery__legend"><?php esc_html_e( 'Pickup location', 'paga' ); ?> <?php echo $req; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></legend>
			<div class="pagapress-delivery__options">
				<?php foreach ( $locations as $loc ) : ?>
					<?php $lid = 'pagapress-delivery-location-' . $loc['id']; ?>
					<label class="pagapress-delivery__option pagapress-delivery__location" for="<?php echo esc_attr( $lid ); ?>">
						<input type="radio" id="<?php echo esc_attr( $lid ); ?>" name="pagapress_delivery_location" value="<?php echo esc_attr( $loc['id'] ); ?>" <?php checked( $loc['checked'] ); ?> />
						<span class="pagapress-delivery__slot-label"><strong><?php echo esc_html( $loc['name'] ); ?></strong>
							<?php if ( $loc['address'] ) : ?>
								<span class="pagapress-delivery__address"><?php echo nl2br( esc_html( $loc['address'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
							<?php endif; ?>
						</span>
					</label>
				<?php endforeach; ?>
			</div>
		</fieldset>
	<?php endif; ?>

	<?php if ( $needs_location ) : ?>
		<p class="pagapress-delivery__hint"><?php esc_html_e( 'Choose a pickup location to see the available dates and times.', 'paga' ); ?></p>
	<?php elseif ( ! $dates ) : ?>
		<p class="pagapress-delivery__empty" role="status">
			<?php echo esc_html( $pickup ? __( 'There are no pickup dates available at the moment.', 'paga' ) : __( 'There are no delivery dates available at the moment.', 'paga' ) ); ?>
		</p>
	<?php elseif ( 'native' === $picker ) : ?>
		<p class="form-row pagapress-delivery__native">
			<label for="pagapress-delivery-date-input"><?php echo esc_html( $pickup ? __( 'Pickup date', 'paga' ) : __( 'Delivery date', 'paga' ) ); ?> <?php echo $date_required ? $req : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
			<input type="date" class="input-text" id="pagapress-delivery-date-input" name="pagapress_delivery_date" value="<?php echo esc_attr( $selected_date ); ?>" min="<?php echo esc_attr( $min ); ?>" max="<?php echo esc_attr( $max ); ?>" data-dates="<?php echo esc_attr( wp_json_encode( array_column( $dates, 'date' ) ) ); ?>" aria-describedby="pagapress-delivery-date-msg" <?php echo $date_required ? 'aria-required="true"' : ''; ?> />
			<span class="pagapress-delivery__msg" id="pagapress-delivery-date-msg"></span>
		</p>
		<?php if ( ! empty( $why ) ) : ?>
			<p class="pagapress-delivery__why"><?php echo esc_html( $why ); ?></p>
		<?php endif; ?>
		<?php if ( $uses_slots ) : ?>
			<div class="pagapress-delivery__native-slots" data-pagapress-native-slots>
				<?php
				foreach ( $dates as $d ) {
					if ( $d['checked'] ) {
						$render_slots( $d, true );
					}
				}
				?>
			</div>
		<?php endif; ?>
	<?php else : ?>
		<fieldset class="pagapress-delivery__group pagapress-delivery__dates">
			<legend class="pagapress-delivery__legend"><?php echo esc_html( $pickup ? __( 'Pickup date', 'paga' ) : __( 'Delivery date', 'paga' ) ); ?> <?php echo $date_required ? $req : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></legend>
			<?php if ( ! $date_required ) : ?>
				<div class="pagapress-delivery__chips">
					<label class="pagapress-delivery__chip pagapress-delivery__chip--any">
						<input type="radio" class="pagapress-delivery__chip-input" name="pagapress_delivery_date" value="" <?php checked( '' === $selected_date ); ?> />
						<span class="pagapress-delivery__chip-body"><?php esc_html_e( 'No preference', 'paga' ); ?></span>
					</label>
				</div>
			<?php endif; ?>
			<?php foreach ( $groups as $gi => $group ) : ?>
				<div class="pagapress-delivery__week" role="group" aria-labelledby="pagapress-delivery-week-<?php echo (int) $gi; ?>">
					<p class="pagapress-delivery__week-title" id="pagapress-delivery-week-<?php echo (int) $gi; ?>"><?php echo esc_html( $group['label'] ); ?></p>
					<div class="pagapress-delivery__chips">
						<?php foreach ( $group['dates'] as $d ) : ?>
							<?php $did = 'pagapress-delivery-date-' . $d['date']; ?>
							<label class="pagapress-delivery__chip" for="<?php echo esc_attr( $did ); ?>">
								<input type="radio" class="pagapress-delivery__chip-input" id="<?php echo esc_attr( $did ); ?>" name="pagapress_delivery_date" value="<?php echo esc_attr( $d['date'] ); ?>" data-long="<?php echo esc_attr( $d['long'] ); ?>" data-slots="<?php echo (int) count( $d['slots'] ); ?>" <?php checked( $d['checked'] ); ?> />
								<span class="pagapress-delivery__chip-body" aria-hidden="true">
									<span class="pagapress-delivery__dow"><?php echo esc_html( $d['weekday'] ); ?></span>
									<span class="pagapress-delivery__day"><?php echo esc_html( $d['day'] ); ?></span>
								</span>
								<span class="pagapress-sr-only"><?php echo esc_html( $d['long'] ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endforeach; ?>
		</fieldset>
		<?php if ( ! empty( $why ) ) : ?>
			<p class="pagapress-delivery__why"><?php echo esc_html( $why ); ?></p>
		<?php endif; ?>
		<?php if ( $uses_slots ) : ?>
			<?php if ( '' === $selected_date ) : ?>
				<p class="pagapress-delivery__hint" data-pagapress-slot-hint><?php esc_html_e( 'Choose a date to see the available times.', 'paga' ); ?></p>
			<?php endif; ?>
			<?php
			foreach ( $dates as $d ) {
				$render_slots( $d, $d['checked'] );
			}
			?>
		<?php endif; ?>
	<?php endif; ?>
</div>
