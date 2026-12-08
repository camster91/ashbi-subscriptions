<?php
declare( strict_types=1 );

namespace Ashbi\Subscriptions\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The WordPress.org upload runs only when Cameron starts it by hand: a private
 * repository on this plan cannot require an approver, so publishing a GitHub
 * release must never start it.
 */
final class DeployWorkflowTest extends TestCase {

	private function workflow(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/.github/workflows/deploy-wporg.yml' );
	}

	private function triggers(): string {
		self::assertSame( 1, preg_match( '/^on:[ \t]*\n((?:[ \t]+.*\n|[ \t]*\n)*)/m', $this->workflow(), $on ), 'on: block present' );
		return $on[1];
	}

	public function test_only_a_manual_start_runs_the_upload(): void {
		preg_match_all( '/^  ([a-z_]+):/m', $this->triggers(), $events );
		self::assertSame( array( 'workflow_dispatch' ), $events[1], 'the only trigger is a manual start' );
	}

	public function test_the_manual_start_names_the_release_tag_and_defaults_to_a_dry_run(): void {
		$on = $this->triggers();
		self::assertSame( 1, preg_match( '/^      tag:\s*\n(?:        .*\n)*?        required: true\s*$/m', $on ), 'a required tag input' );
		self::assertSame( 1, preg_match( '/^      dry-run:\s*\n(?:        .*\n)*?        default: true\s*$/m', $on ), 'dry run is the default' );
	}

	public function test_the_upload_builds_the_named_tag_and_checks_its_version(): void {
		$workflow = $this->workflow();
		self::assertStringContainsString( 'ref: refs/tags/${{ inputs.tag }}', $workflow, 'checks out the tag, not the branch' );
		self::assertSame( 1, preg_match( '/"\$\{TAG#v\}" != "\$VERSION"/', $workflow ), 'the tag must match the plugin version' );
		self::assertStringNotContainsString( "github.event_name == 'release'", $workflow );
		self::assertStringNotContainsString( 'github.event_name == "release"', $workflow );
	}
}
