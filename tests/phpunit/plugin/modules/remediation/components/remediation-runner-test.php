<?php
namespace EA11y\Tests\Modules\Remediation\Components;

use EA11y\Modules\Remediation\Components\Remediation_Runner;
use Eunit\Cases\Unit_Test;
use ReflectionClass;

/**
 * Class Remediation_Runner_Test
 *
 * Covers the inline <script>/<style> stash-and-restore around the
 * DOMDocument round-trip, including visitor-planted placeholders.
 */
class Remediation_Runner_Test extends Unit_Test {

	private function make_runner(): Remediation_Runner {
		return ( new ReflectionClass( Remediation_Runner::class ) )->newInstanceWithoutConstructor();
	}

	private function call_private( Remediation_Runner $runner, string $method, ...$args ) {
		$reflection = new \ReflectionMethod( Remediation_Runner::class, $method );
		$reflection->setAccessible( true );

		return $reflection->invoke( $runner, ...$args );
	}

	private function render( string $buffer ): string {
		return $this->call_private( $this->make_runner(), 'generate_remediation_dom', $buffer );
	}

	public function test_planted_placeholders_in_attributes_do_not_receive_restored_markup() {
		$planted = '';
		for ( $i = 0; $i < 4; $i++ ) {
			$planted .= '&lt;!--EA11YPROTECT' . $i . '--&gt;';
			$planted .= '&lt;!--EA11YPROTECT_' . $i . '--&gt;';
			$planted .= '&lt;!--EA11YPROTECT__' . $i . '--&gt;';
		}
		$planted .= '&lt;!--a--!&gt;&lt;img src=x onerror=alert(1)&gt;--&gt;';

		$scripts = [
			'<script id="first-js" src="https://example.org/first.js"></script>', // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript
			'<style id="inline-css">a > b { color: red; }</style>',
			'<script id="inline-js">var a = 1 < 2 && 3 > 2;</script>',
			'<script id="last-js" src="https://example.org/last.js"></script>', // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript
		];

		$buffer = '<html><head><title>t</title></head><body>' .
			'<p><a href="https://example.org" title="' . $planted . '">source</a></p>' .
			implode( '', $scripts ) .
			'</body></html>';

		$html = $this->render( $buffer );

		$this->assertDoesNotMatchRegularExpression( '/title="[^"]*<(script|style)\b/i', $html );
		foreach ( $scripts as $script ) {
			$this->assertSame( 1, substr_count( $html, $script ), $script );
		}
	}

	public function test_inline_assets_survive_round_trip_verbatim_and_in_order() {
		$first  = '<script>if ( a < b && c > d ) { document.write( "<p>&amp;</p>" ); }</script>';
		$second = '<style>.x > .y::after { content: "&"; }</style>';
		$third  = '<script type="application/ld+json">{"name":"A & B <c>"}</script>';

		$buffer = '<html><head>' . $first . $second . '</head><body><div>content</div>' . $third . '</body></html>';

		$html = $this->render( $buffer );

		$first_pos  = strpos( $html, $first );
		$second_pos = strpos( $html, $second );
		$third_pos  = strpos( $html, $third );

		$this->assertNotFalse( $first_pos );
		$this->assertNotFalse( $second_pos );
		$this->assertNotFalse( $third_pos );
		$this->assertTrue( $first_pos < $second_pos && $second_pos < $third_pos );
		$this->assertStringNotContainsString( 'EA11YPROTECT', $html );
	}

	public function test_placeholder_keys_are_unique_per_request() {
		$buffer = '<p>a</p><script>var a = 1;</script>';
		$runner = $this->make_runner();

		[ , $first ]  = $this->call_private( $runner, 'stash_inline_assets', $buffer );
		[ , $second ] = $this->call_private( $runner, 'stash_inline_assets', $buffer );

		$this->assertCount( 1, $first );
		$this->assertCount( 1, $second );
		$this->assertNotSame( array_keys( $first ), array_keys( $second ) );
		$this->assertMatchesRegularExpression( '/^EA11YPROTECT_[a-f0-9]{32}_0$/', array_key_first( $first ) );
	}
}
