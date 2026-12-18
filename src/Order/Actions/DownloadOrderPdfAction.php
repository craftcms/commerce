<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Order\Actions;

use CraftCms\Cms\Element\Actions\ClientAction;
use CraftCms\Cms\Element\Actions\ElementAction;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Pdf\Data\Pdf;
use CraftCms\Commerce\Pdf\Pdfs;
use CraftCms\Commerce\Store\Data\Store;
use RuntimeException;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

use function CraftCms\Cms\renderSandboxedObjectTemplate;
use function CraftCms\Cms\t;

class DownloadOrderPdfAction extends ElementAction
{
    public const TYPE_ZIP_ARCHIVE = 'zipArchive';
    public const TYPE_PDF_COLLATED = 'pdfCollated';
    public const CLIENT_EVENT = 'commerce:download-order-pdf';

    #[\Override]
    public static function isDownload(): bool
    {
        return true;
    }

    public ?int $pdfId = null;

    public string $downloadType = self::TYPE_PDF_COLLATED;

    public ?int $storeId = null;

    /**
     * Offers the action as a client action, so the page can ask for the PDF and download type
     * before posting this action to `element-indexes/perform-action` with them.
     */
    public static function clientAction(Store $store, Site $site): ClientAction
    {
        return new ClientAction(
            key: self::class,
            label: t('Download PDF', category: 'commerce'),
            event: self::CLIENT_EVENT,
            detail: [
                'url' => Url::actionUrl('element-indexes/perform-action', ['site' => $site->handle]),
                'body' => ['elementAction' => self::class],
                'pdfs' => app(Pdfs::class)->getAllEnabledPdfs($store->id)
                    ->map(fn(Pdf $pdf): array => [
                        'id' => (int)$pdf->id,
                        'name' => t((string)$pdf->name, category: 'site'),
                    ])
                    ->values()
                    ->all(),
            ],
        );
    }

    public function getTriggerLabel(): string
    {
        return t('Download PDF', category: 'commerce');
    }

    public function performAction(ElementQueryInterface $query): bool
    {
        if ($this->storeId === null) {
            throw new RuntimeException('Invalid store ID');
        }

        $pdfsService = app(Pdfs::class);

        $pdfId = $this->pdfId;
        if ($pdfId === null) {
            throw new RuntimeException('Invalid PDF ID');
        }

        $pdf = $pdfsService->getPdfById($pdfId, $this->storeId);

        if (!$pdf) {
            throw new RuntimeException("Invalid PDF ID: '" . $pdfId . "'");
        }

        /** @var Order[] $orders */
        $orders = $query->all();

        if (empty($orders)) {
            return false;
        }

        // Only one order, download single PDF
        if (count($orders) === 1 && $this->downloadType === self::TYPE_PDF_COLLATED) {
            $order = reset($orders);
            $renderedPdf = $pdfsService->renderPdfForOrder($order, '', null, [], $pdf);
            $filename = $this->pdfFileName($pdf, $order);
            $this->setResponse($this->fileResponse($renderedPdf, $filename, 'application/pdf'));
            return true;
        }

        // Download collated in single PDF file
        if ($this->downloadType === self::TYPE_PDF_COLLATED) {
            $merger = new Fpdi();
            foreach ($orders as $order) {
                $renderedPdf = $pdfsService->renderPdfForOrder($order, '', null, [], $pdf);
                $pageCount = $merger->setSourceFile(StreamReader::createByString($renderedPdf));
                for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                    $template = $merger->importPage($pageNo);
                    $size = $merger->getTemplateSize($template);
                    $merger->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $merger->useTemplate($template);
                }
            }
            $this->setResponse($this->fileResponse($merger->Output('S'), 'Orders.pdf', 'application/pdf'));
            return true;
        }

        // If it is not collated, then it is a zip request
        $zip = new ZipArchive();
        $zipPath = Path::temp() . '/' . (string)Str::uuid() . '.zip';

        if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Cannot create zip at ' . $zipPath);
        }

        foreach ($orders as $order) {
            $renderedPdf = $pdfsService->renderPdfForOrder($order, '', null, [], $pdf);
            $filename = $this->pdfFileName($pdf, $order);
            $zip->addFromString($filename, $renderedPdf);
        }

        $zip->close();
        $this->setResponse($this->fileResponse((string)file_get_contents($zipPath), 'Orders.zip', 'application/zip'));
        unlink($zipPath);

        return true;
    }

    private function fileResponse(string $content, string $filename, string $contentType): Response
    {
        return new Response(
            content: $content,
            status: 200,
            headers: [
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
                'Content-Type' => $contentType,
            ],
        );
    }

    /**
     * Returns a PDF's file name
     */
    private function pdfFileName(Pdf $pdf, Order $order): string
    {
        $fileName = $pdf->fileNameFormat
            ? renderSandboxedObjectTemplate($pdf->fileNameFormat, $order, $order->getObjectTemplateVariables())
            : '';

        if (!$fileName) {
            $fileName = $pdf->handle . '-' . $order->number;
        }

        return $fileName . '.pdf';
    }
}
