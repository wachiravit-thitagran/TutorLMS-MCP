<?php

use PHPUnit\Framework\TestCase;
use TutorLMS_MCP\Quiz_Audit;

final class QuizAuditTest extends TestCase {
	public function test_choice_ids_accepts_native_formats(): void {
		$this->assertSame( array( 12 ), Quiz_Audit::choice_ids( '12', 'single_choice' ) );
		$this->assertSame( array( 34 ), Quiz_Audit::choice_ids( '34', 'true_false' ) );
		$this->assertSame( array( 12, 34 ), Quiz_Audit::choice_ids( serialize( array( '12', 34 ) ), 'multiple_choice' ) );
		$this->assertSame( array( 12, 12 ), Quiz_Audit::choice_ids( serialize( array( 12, 12 ) ), 'multiple_choice' ) );
		$this->assertSame( array( 12, 34 ), Quiz_Audit::choice_ids( serialize( array( 2 => 12, 5 => '34' ) ), 'multiple_choice' ) );
	}
	public function test_rejects_non_choice_and_malformed_payloads(): void {
		foreach ( array( '', 'a:0:{}', 'a:1:{i:0;s:2:"12";}garbage', 'a:2:{i:0;i:12;}', 'a:1:{i:0;s:3:"12";}', 'a:1:{i:0;O:8:"stdClass":0:{}}', 'a:1:{i:0;i:0;}', '12' ) as $value ) {
			$this->assertNull( Quiz_Audit::choice_ids( $value, 'multiple_choice' ) );
		}
		$this->assertNull( Quiz_Audit::choice_ids( '12.5', 'single_choice' ) );
	}
}
