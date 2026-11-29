<?php
namespace Tests\Unit;
use App\Http\Controllers\Sensaciones\CreatorCloudController;
use PHPUnit\Framework\TestCase;
class NexoraCloudHeaderTest extends TestCase
{
    public function test_header_checks_reject_mismatched_formats(): void {
        $this->assertTrue(CreatorCloudController::validHeader('image/png',"\x89PNG\r\n\x1a\n"));
        $this->assertTrue(CreatorCloudController::validHeader('video/mp4',"\x00\x00\x00\x18ftypisom"));
        $this->assertFalse(CreatorCloudController::validHeader('video/mp4','not a video'));
        $this->assertFalse(CreatorCloudController::validHeader('image/jpeg','<html>'));
        $this->assertFalse(CreatorCloudController::validHeader('image/svg+xml','<svg>'));
    }
}
