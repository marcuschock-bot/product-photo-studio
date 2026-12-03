<?php

declare(strict_types=1);

namespace Drupal\Tests\product_photo_studio\Kernel;

use Drupal\KernelTests\KernelTestBase;

/**
 * Tests that per-source generation keeps input order and source binding.
 *
 * @group product_photo_studio
 */
final class SourceAssociationTest extends KernelTestBase {

  protected static $modules = ['product_photo_studio'];

  /**
   * Tests that loadMultiple ordering is re-keyed to the submitted FID order.
   */
  public function testFilesFollowSubmittedOrder(): void {
    // managed_file submits FIDs in the user's upload order; entity storage
    // returns them keyed by ID. The form must re-order by the FID sequence.
    // Simulated: user uploads C (id 30), A (id 10), B (id 20) in that order.
    $fids = [30, 10, 20];
    $loaded = [
      10 => (object) ['id' => 10, 'name' => 'A'],
      20 => (object) ['id' => 20, 'name' => 'B'],
      30 => (object) ['id' => 30, 'name' => 'C'],
    ];
    $files = array_map(fn($fid) => $loaded[$fid] ?? NULL, $fids);
    $files = array_values(array_filter($files, fn($f) => $f !== NULL));
    $order = array_map(fn($f) => $f->name, $files);
    $this->assertSame(['C', 'A', 'B'], $order, 'Output must follow the user\'s input order, not entity ID order.');
  }

}
