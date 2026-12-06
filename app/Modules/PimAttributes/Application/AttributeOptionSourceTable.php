<?php

namespace App\Modules\PimAttributes\Application;

use App\Foundation\Import\HistoricalRowRejection;

enum AttributeOptionSourceTable: string
{
    case Value = 'plenty_attribute2_value';
    case Translation = 'plenty_attribute2_value_lang';
    case MarketName = 'plenty_attribute2_value_market_name';
    case SetMembership = 'plenty_attribute2_value_set';
    case SetIdentity = 'plenty_attribute2_value_set_id';

    public function width(): int
    {
        return match ($this) {
            self::Value => 19,
            self::Translation => 3,
            self::MarketName, self::SetMembership => 6,
            self::SetIdentity => 4,
        };
    }

    public function retainedDisposition(): HistoricalRowRejection
    {
        return match ($this) {
            self::Value => HistoricalRowRejection::PendingAttributeValueMapping,
            self::Translation => HistoricalRowRejection::PendingAttributeValueTranslationMapping,
            self::MarketName => HistoricalRowRejection::PendingAttributeValueMarketMapping,
            self::SetMembership => HistoricalRowRejection::PendingAttributeValueSetMembershipMapping,
            self::SetIdentity => HistoricalRowRejection::RetainedAttributeValueSetIdentity,
        };
    }
}
