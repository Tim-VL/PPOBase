<?php declare(strict_types=1);

namespace PPOBase\Controller\Api;

use PPOBase\Service\StocktakingService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Stocktaking endpoints are restricted to Administration users with product edit permission. */
#[Route(defaults: ['_routeScope' => ['api'], '_acl' => ['product.editor']])]
class StocktakingController
{
    public function __construct(private readonly StocktakingService $stocktaking) {}

    private function run(callable $fn): JsonResponse
    {
        try { return new JsonResponse(['success'=>true, 'data'=>$fn()]); }
        catch (\Throwable $e) {
            // Return actionable validation errors without exposing database internals.
            if ($e instanceof \RuntimeException || $e instanceof \InvalidArgumentException) {
                return new JsonResponse(['success'=>false, 'message'=>$e->getMessage()], 409);
            }
            throw $e;
        }
    }

    private function data(Request $request): array
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) { throw new \InvalidArgumentException('Invalid JSON payload.'); }
        return $data;
    }

    #[Route(path: '/api/_action/ppobase/stocktaking', name: 'api.action.ppobase.stocktaking.index', methods: ['GET'])]
    public function index(): JsonResponse { return $this->run(fn () => $this->stocktaking->index()); }

    #[Route(path: '/api/_action/ppobase/stocktaking', name: 'api.action.ppobase.stocktaking.create', methods: ['POST'])]
    public function create(Context $context): JsonResponse { return $this->run(fn () => $this->stocktaking->create($context)); }

    #[Route(path: '/api/_action/ppobase/stocktaking/search', name: 'api.action.ppobase.stocktaking.search', methods: ['GET'])]
    public function search(Request $request, Context $context): JsonResponse
    { return $this->run(fn () => $this->stocktaking->search((string)$request->query->get('q', ''), $context)); }

    #[Route(path: '/api/_action/ppobase/stocktaking/barcode/link', name: 'api.action.ppobase.stocktaking.barcode.link', methods: ['POST'])]
    public function linkBarcode(Request $request, Context $context): JsonResponse
    {
        return $this->run(function () use ($request, $context): array {
            $data = $this->data($request);
            return $this->stocktaking->linkBarcode(
                (string) ($data['barcode'] ?? ''), (string) ($data['productId'] ?? ''), $context
            );
        });
    }

    #[Route(path: '/api/_action/ppobase/stocktaking/{id}', name: 'api.action.ppobase.stocktaking.detail', methods: ['GET'], requirements: ['id' => '[a-fA-F0-9]{32}'])]
    public function detail(string $id): JsonResponse { return $this->run(fn () => $this->stocktaking->detail($id)); }

    #[Route(path: '/api/_action/ppobase/stocktaking/{id}', name: 'api.action.ppobase.stocktaking.save', methods: ['PATCH'], requirements: ['id' => '[a-fA-F0-9]{32}'])]
    public function save(string $id, Request $request, Context $context): JsonResponse
    { return $this->run(fn () => $this->stocktaking->save($id, $this->data($request), $context)); }

    #[Route(path: '/api/_action/ppobase/stocktaking/{id}', name: 'api.action.ppobase.stocktaking.delete', methods: ['DELETE'], requirements: ['id' => '[a-fA-F0-9]{32}'])]
    public function delete(string $id): JsonResponse
    { return $this->run(function () use ($id): bool { $this->stocktaking->delete($id); return true; }); }

    #[Route(path: '/api/_action/ppobase/stocktaking/{id}/item/{productId}', name: 'api.action.ppobase.stocktaking.removeitem', methods: ['DELETE'], requirements: ['id' => '[a-fA-F0-9]{32}', 'productId' => '[a-fA-F0-9]{32}'])]
    public function remove(string $id, string $productId, Context $context): JsonResponse
    { return $this->run(fn () => $this->stocktaking->removeItem($id, $productId, $context)); }

    #[Route(path: '/api/_action/ppobase/stocktaking/{id}/preview', name: 'api.action.ppobase.stocktaking.preview', methods: ['GET'], requirements: ['id' => '[a-fA-F0-9]{32}'])]
    public function preview(string $id, Context $context): JsonResponse
    { return $this->run(fn () => $this->stocktaking->preview($id, $context)); }

    #[Route(path: '/api/_action/ppobase/stocktaking/{id}/book', name: 'api.action.ppobase.stocktaking.book', methods: ['POST'], requirements: ['id' => '[a-fA-F0-9]{32}'])]
    public function book(string $id, Request $request, Context $context): JsonResponse
    { return $this->run(fn () => $this->stocktaking->book($id, $this->data($request), $context)); }

    #[Route(path: '/api/_action/ppobase/stocktaking/{id}/export', name: 'api.action.ppobase.stocktaking.export', methods: ['GET'], requirements: ['id' => '[a-fA-F0-9]{32}'])]
    public function export(string $id): Response
    {
        $head = $this->stocktaking->detail($id);
        // A genuine .xlsx generated with ZipArchive; no additional Composer dependency.
        $tmp = tempnam(sys_get_temp_dir(), 'ppobase-st-');
        if ($tmp === false) { throw new \RuntimeException('Could not create export file.'); }
        try {
            $zip = new \ZipArchive();
            if ($zip->open($tmp, (\ZipArchive::CREATE | \ZipArchive::OVERWRITE)) !== true) {
                throw new \RuntimeException('Could not open Excel export.');
            }
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Stocktaking" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
            $columns = ['SKU','Product','Purchase price','Currency','EAN','Stock at first count','Counted stock','Difference','Changed by','Last changed'];
            $rows = [$columns];
            foreach ($head['items'] as $item) {
                $rows[] = [$item['sku'], $item['name'], $item['purchasePrice'] !== null ? (float) $item['purchasePrice'] : null, $item['purchaseCurrency'],
                    $item['ean'], (int)$item['stockAtCount'], (int)$item['countedStock'],
                    (int)$item['countedStock']-(int)$item['stockAtCount'], $item['changedBy'], $item['updatedAt']];
            }
            $xml = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
            foreach ($rows as $n=>$row) {
                $xml .= '<row r="'.($n+1).'">';
                foreach ($row as $value) {
                    if (is_numeric($value) && !is_string($value)) { $xml .= '<c><v>'.$value.'</v></c>'; }
                    else { $xml .= '<c t="inlineStr"><is><t>'.htmlspecialchars((string)($value??''), ENT_XML1|ENT_QUOTES, 'UTF-8').'</t></is></c>'; }
                }
                $xml .= '</row>';
            }
            $zip->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
            $zip->close();
            $bytes = file_get_contents($tmp);
            if ($bytes === false) { throw new \RuntimeException('Could not read Excel export.'); }
            return new Response($bytes, 200, [
                'Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition'=>'attachment; filename="'.$head['reference'].'.xlsx"',
                'Cache-Control'=>'no-store',
            ]);
        } finally { @unlink($tmp); }
    }
}
