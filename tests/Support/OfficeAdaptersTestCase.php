<?php

declare(strict_types=1);

namespace Vaulter\Ai\Tests\Support;

/**
 * Isolated Testbench harness booting Core + optional Office SPI adapters
 * (HTML, PDF, Slides, Board, Mail, Cloud) in real Laravel boot + Octane freeze order.
 */
abstract class OfficeAdaptersTestCase extends OfficeTestCase
{
    protected bool $bootVaulterDomain = false;

    protected bool $bootVaulterSheets = false;

    protected bool $bootDocumentsAi = false;

    protected bool $bootSheetsAi = false;

    protected bool $bootHtmlAi = true;

    protected bool $bootPdfAi = true;

    protected bool $bootSlidesAi = true;

    protected bool $bootBoardAi = true;

    protected bool $bootMailAi = true;

    protected bool $bootCloudAi = true;
}
