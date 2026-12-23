<?php
namespace App\Support;
final class PromptPayQr {
    private static function tlv(string $id, string $value): string {
        return $id.str_pad((string)strlen($value), 2, '0', STR_PAD_LEFT).$value;
    }
    public static function payload(string $taxId, int $satang): string {
        if (!preg_match('/^[0-9]{13}$/D', $taxId) || $satang < 1 || $satang > 99999999999) throw new \InvalidArgumentException('Invalid QR inputs');
        $amount = intdiv($satang,100).'.'.str_pad((string)($satang%100),2,'0',STR_PAD_LEFT);
        $merchant = self::tlv('00','A000000677010111').self::tlv('02',$taxId);
        $body = '000201010212'.self::tlv('29',$merchant).'5303764'.self::tlv('54',$amount).'5802TH6304';
        $crc=0xffff;
        foreach (str_split($body) as $byte) {
            $crc ^= ord($byte)<<8;
            for($i=0;$i<8;$i++) $crc=(($crc<<1) ^ (($crc&0x8000)?0x1021:0))&0xffff;
        }
        return $body.sprintf('%04X',$crc);
    }
}
