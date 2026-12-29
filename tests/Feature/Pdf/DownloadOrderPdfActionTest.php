<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Commerce\Order\Actions\DownloadOrderPdfAction;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Pdf\Data\Pdf;
use CraftCms\Commerce\Pdf\Pdfs;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

function renderedTestPdf(string $orientation, int $pages): string
{
    $pdf = new FPDF($orientation);
    for ($i = 0; $i < $pages; $i++) {
        $pdf->AddPage();
    }

    return $pdf->Output('S');
}

test('collated downloads merge every page of each order’s PDF, keeping each page’s orientation', function() {
    $pdfs = Mockery::mock(Pdfs::class)->makePartial();
    $pdfs->shouldReceive('getPdfById')->andReturn(new Pdf(['id' => 1, 'name' => 'Order', 'handle' => 'order']));
    $pdfs->shouldReceive('renderPdfForOrder')->andReturn(renderedTestPdf('P', 2), renderedTestPdf('L', 1));
    app()->instance(Pdfs::class, $pdfs);

    $query = Mockery::mock(ElementQueryInterface::class);
    $query->shouldReceive('all')->andReturn([new Order(), new Order()]);

    $action = new DownloadOrderPdfAction();
    $action->pdfId = 1;
    $action->storeId = 1;

    expect($action->performAction($query))->toBeTrue();

    $merged = new Fpdi();
    expect($merged->setSourceFile(StreamReader::createByString($action->getResponse()->getContent())))->toBe(3)
        ->and($merged->getTemplateSize($merged->importPage(1))['orientation'])->toBe('P')
        ->and($merged->getTemplateSize($merged->importPage(3))['orientation'])->toBe('L');
});
