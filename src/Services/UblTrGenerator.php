<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use DOMDocument;
use InvalidArgumentException;

/**
 * Generates GİB UBL-TR 1.2 compliant e-Fatura XML output.
 */
final class UblTrGenerator
{
    private const NS_INVOICE = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
    private const NS_CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    private const NS_CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    public function __construct(private Database $db, private array $config)
    {
    }

    public function generateInvoiceXml(int $faturaId): string
    {
        $fatura = $this->db->fetchOne('SELECT * FROM faturalar WHERE id = :id', [':id' => $faturaId]);
        if (!$fatura) {
            throw new InvalidArgumentException('Fatura bulunamadı.');
        }

        $cari = $this->db->fetchOne('SELECT * FROM cariler WHERE id = :id', [':id' => (int)$fatura['cari_id']]);
        $lines = $this->db->fetchAll(
            'SELECT fs.*, u.stok_kodu, u.urun_adi FROM fatura_satirlari fs JOIN urunler u ON u.id = fs.urun_id WHERE fs.fatura_id = :fid ORDER BY fs.id ASC',
            [':fid' => $faturaId]
        );

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;

        $root = $doc->createElementNS(self::NS_INVOICE, 'Invoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', self::NS_CAC);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', self::NS_CBC);
        $doc->appendChild($root);

        $this->addCbc($doc, $root, 'UBLVersionID', '2.1');
        $this->addCbc($doc, $root, 'CustomizationID', 'TR1.2');
        $this->addCbc($doc, $root, 'ProfileID', 'TICARIFATURA');
        $this->addCbc($doc, $root, 'ID', $fatura['fatura_no']);
        $this->addCbc($doc, $root, 'CopyIndicator', 'false');
        $this->addCbc($doc, $root, 'UUID', $this->deterministicUuid((string)$fatura['fatura_no']));
        $this->addCbc($doc, $root, 'IssueDate', $fatura['fatura_tarihi']);
        $this->addCbc($doc, $root, 'IssueTime', '12:00:00');
        $this->addCbc($doc, $root, 'InvoiceTypeCode', 'SATIS');
        $this->addCbc($doc, $root, 'DocumentCurrencyCode', $fatura['doviz'] ?: 'TRY');
        $this->addCbc($doc, $root, 'LineCountNumeric', (string)count($lines));

        // Supplier (Demirtaş Yapı Market)
        $company = $this->config['company'];
        $supWrapper = $doc->createElementNS(self::NS_CAC, 'cac:AccountingSupplierParty');
        $supParty = $doc->createElementNS(self::NS_CAC, 'cac:Party');
        $this->addPartyId($doc, $supParty, $company['vkn'], 'VKN');
        $this->addPartyName($doc, $supParty, $company['title']);
        $this->addAddress($doc, $supParty, $company['address'], $company['city'], $company['country']);
        $this->addTaxScheme($doc, $supParty, $company['tax_office']);
        $supWrapper->appendChild($supParty);
        $root->appendChild($supWrapper);

        // Customer
        $custVkn = preg_replace('/\D+/', '', (string)($cari['vkn_tckn'] ?? ''));
        $scheme = strlen($custVkn) === 11 ? 'TCKN' : 'VKN';
        if ($custVkn === '' || (strlen($custVkn) !== 10 && strlen($custVkn) !== 11)) {
            $custVkn = '11111111111';
            $scheme = 'TCKN';
        }
        $custWrapper = $doc->createElementNS(self::NS_CAC, 'cac:AccountingCustomerParty');
        $custParty = $doc->createElementNS(self::NS_CAC, 'cac:Party');
        $this->addPartyId($doc, $custParty, $custVkn, $scheme);
        $this->addPartyName($doc, $custParty, (string)$cari['unvan']);
        $this->addAddress($doc, $custParty, (string)($cari['ilce'] ?? 'Merkez'), (string)($cari['il'] ?? 'Sivas'), 'Türkiye');
        $this->addTaxScheme($doc, $custParty, (string)($cari['vergi_dairesi'] ?? 'Merkez'));
        $custWrapper->appendChild($custParty);
        $root->appendChild($custWrapper);

        $currency = $fatura['doviz'] ?: 'TRY';

        // TaxTotal grouped by VAT rate
        $vatGroups = [];
        $lineExtensionSum = 0.0;
        $totalDiscountSum = 0.0;
        foreach ($lines as $l) {
            $lineGross = round((float)$l['baz_miktar'] * (float)$l['birim_fiyat'], 2);
            $lineDisc = round($lineGross * ((float)$l['satir_iskonto_orani'] / 100.0), 2) + (float)$l['genel_iskonto_payi'];
            $lineExtensionSum = round($lineExtensionSum + $lineGross, 2);
            $totalDiscountSum = round($totalDiscountSum + $lineDisc, 2);

            $rateKey = number_format((float)$l['kdv_orani'], 2, '.', '');
            if (!isset($vatGroups[$rateKey])) {
                $vatGroups[$rateKey] = ['rate' => (float)$l['kdv_orani'], 'base' => 0.0, 'vat' => 0.0];
            }
            $vatGroups[$rateKey]['base'] = round($vatGroups[$rateKey]['base'] + (float)$l['matrah'], 2);
            $vatGroups[$rateKey]['vat'] = round($vatGroups[$rateKey]['vat'] + (float)$l['kdv_tutari'], 2);
        }

        $taxTotal = $doc->createElementNS(self::NS_CAC, 'cac:TaxTotal');
        $this->addAmount($doc, $taxTotal, 'TaxAmount', (float)$fatura['kdv_toplam'], $currency);
        foreach ($vatGroups as $vg) {
            $sub = $doc->createElementNS(self::NS_CAC, 'cac:TaxSubtotal');
            $this->addAmount($doc, $sub, 'TaxableAmount', $vg['base'], $currency);
            $this->addAmount($doc, $sub, 'TaxAmount', $vg['vat'], $currency);
            $this->addCbc($doc, $sub, 'Percent', number_format($vg['rate'], 2, '.', ''));
            $cat = $doc->createElementNS(self::NS_CAC, 'cac:TaxCategory');
            $sch = $doc->createElementNS(self::NS_CAC, 'cac:TaxScheme');
            $this->addCbc($doc, $sch, 'Name', 'KDV');
            $this->addCbc($doc, $sch, 'TaxTypeCode', '0015');
            $cat->appendChild($sch);
            $sub->appendChild($cat);
            $taxTotal->appendChild($sub);
        }
        $root->appendChild($taxTotal);

        // LegalMonetaryTotal
        $lmt = $doc->createElementNS(self::NS_CAC, 'cac:LegalMonetaryTotal');
        $this->addAmount($doc, $lmt, 'LineExtensionAmount', (float)$fatura['ara_toplam'], $currency);
        $this->addAmount($doc, $lmt, 'TaxExclusiveAmount', (float)$fatura['kdv_matrahi'], $currency);
        $this->addAmount($doc, $lmt, 'TaxInclusiveAmount', (float)$fatura['genel_toplam'], $currency);
        $this->addAmount($doc, $lmt, 'AllowanceTotalAmount', (float)$fatura['iskonto_toplam'], $currency);
        $this->addAmount($doc, $lmt, 'PayableAmount', (float)$fatura['genel_toplam'], $currency);
        $root->appendChild($lmt);

        // InvoiceLines
        foreach ($lines as $idx => $l) {
            $invLine = $doc->createElementNS(self::NS_CAC, 'cac:InvoiceLine');
            $this->addCbc($doc, $invLine, 'ID', (string)($idx + 1));

            $qtyEl = $doc->createElementNS(self::NS_CBC, 'cbc:InvoicedQuantity', number_format((float)$l['baz_miktar'], 4, '.', ''));
            $qtyEl->setAttribute('unitCode', $this->mapUnitCode((string)$l['birim']));
            $invLine->appendChild($qtyEl);

            $this->addAmount($doc, $invLine, 'LineExtensionAmount', (float)$l['matrah'], $currency);

            $lineTotalDisc = round(
                (round((float)$l['baz_miktar'] * (float)$l['birim_fiyat'], 2) * ((float)$l['satir_iskonto_orani'] / 100.0))
                + (float)$l['genel_iskonto_payi'],
                2
            );
            if ($lineTotalDisc > 0) {
                $ac = $doc->createElementNS(self::NS_CAC, 'cac:AllowanceCharge');
                $this->addCbc($doc, $ac, 'ChargeIndicator', 'false');
                $this->addCbc($doc, $ac, 'AllowanceChargeReason', 'İskonto');
                $this->addAmount($doc, $ac, 'Amount', $lineTotalDisc, $currency);
                $invLine->appendChild($ac);
            }

            $lTax = $doc->createElementNS(self::NS_CAC, 'cac:TaxTotal');
            $this->addAmount($doc, $lTax, 'TaxAmount', (float)$l['kdv_tutari'], $currency);
            $lSub = $doc->createElementNS(self::NS_CAC, 'cac:TaxSubtotal');
            $this->addAmount($doc, $lSub, 'TaxableAmount', (float)$l['matrah'], $currency);
            $this->addAmount($doc, $lSub, 'TaxAmount', (float)$l['kdv_tutari'], $currency);
            $this->addCbc($doc, $lSub, 'Percent', number_format((float)$l['kdv_orani'], 2, '.', ''));
            $lCat = $doc->createElementNS(self::NS_CAC, 'cac:TaxCategory');
            $lSch = $doc->createElementNS(self::NS_CAC, 'cac:TaxScheme');
            $this->addCbc($doc, $lSch, 'Name', 'KDV');
            $this->addCbc($doc, $lSch, 'TaxTypeCode', '0015');
            $lCat->appendChild($lSch);
            $lSub->appendChild($lCat);
            $lTax->appendChild($lSub);
            $invLine->appendChild($lTax);

            $item = $doc->createElementNS(self::NS_CAC, 'cac:Item');
            $this->addCbc($doc, $item, 'Name', (string)$l['urun_adi']);
            $sellersId = $doc->createElementNS(self::NS_CAC, 'cac:SellersItemIdentification');
            $this->addCbc($doc, $sellersId, 'ID', (string)$l['stok_kodu']);
            $item->appendChild($sellersId);
            $invLine->appendChild($item);

            $price = $doc->createElementNS(self::NS_CAC, 'cac:Price');
            $this->addAmount($doc, $price, 'PriceAmount', (float)$l['birim_fiyat'], $currency);
            $invLine->appendChild($price);

            $root->appendChild($invLine);
        }

        return $doc->saveXML() ?: '';
    }

    private function addCbc(DOMDocument $doc, \DOMElement $parent, string $name, string $value): void
    {
        $el = $doc->createElementNS(self::NS_CBC, 'cbc:' . $name);
        $el->appendChild($doc->createTextNode($value));
        $parent->appendChild($el);
    }

    private function addAmount(DOMDocument $doc, \DOMElement $parent, string $name, float $amount, string $currency): void
    {
        $el = $doc->createElementNS(self::NS_CBC, 'cbc:' . $name, number_format($amount, 2, '.', ''));
        $el->setAttribute('currencyID', $currency);
        $parent->appendChild($el);
    }

    private function addPartyId(DOMDocument $doc, \DOMElement $party, string $id, string $scheme): void
    {
        $pid = $doc->createElementNS(self::NS_CAC, 'cac:PartyIdentification');
        $el = $doc->createElementNS(self::NS_CBC, 'cbc:ID', $id);
        $el->setAttribute('schemeID', $scheme);
        $pid->appendChild($el);
        $party->appendChild($pid);
    }

    private function addPartyName(DOMDocument $doc, \DOMElement $party, string $name): void
    {
        $pn = $doc->createElementNS(self::NS_CAC, 'cac:PartyName');
        $this->addCbc($doc, $pn, 'Name', $name);
        $party->appendChild($pn);
    }

    private function addAddress(DOMDocument $doc, \DOMElement $party, string $street, string $city, string $country): void
    {
        $addr = $doc->createElementNS(self::NS_CAC, 'cac:PostalAddress');
        $this->addCbc($doc, $addr, 'StreetName', $street);
        $this->addCbc($doc, $addr, 'CityName', $city);
        $c = $doc->createElementNS(self::NS_CAC, 'cac:Country');
        $this->addCbc($doc, $c, 'Name', $country);
        $addr->appendChild($c);
        $party->appendChild($addr);
    }

    private function addTaxScheme(DOMDocument $doc, \DOMElement $party, string $taxOffice): void
    {
        $pts = $doc->createElementNS(self::NS_CAC, 'cac:PartyTaxScheme');
        $ts = $doc->createElementNS(self::NS_CAC, 'cac:TaxScheme');
        $this->addCbc($doc, $ts, 'Name', $taxOffice);
        $pts->appendChild($ts);
        $party->appendChild($pts);
    }

    private function mapUnitCode(string $unit): string
    {
        return match (strtoupper($unit)) {
            'KG' => 'KGM',
            'TON' => 'TNE',
            'TORBA' => 'BG',
            'M2' => 'MTK',
            'M' => 'MTR',
            'KUTU' => 'BX',
            'PAKET' => 'PK',
            default => 'C62',
        };
    }

    private function deterministicUuid(string $seed): string
    {
        $h = md5('UBL-TR-' . $seed);
        return sprintf('%s-%s-4%s-8%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 17, 3), substr($h, 20, 12));
    }
}
