<?php

namespace App\Modules\PimProperties\Domain;

enum PropertySourceTable: string
{
    case Property2 = 'plenty_property2';
    case Group2 = 'plenty_property2_group';
    case GroupName2 = 'plenty_property2_group_name';
    case GroupOption2 = 'plenty_property2_group_option';
    case Name2 = 'plenty_property2_name';
    case Option2 = 'plenty_property2_option';
    case Selection2 = 'plenty_property2_selection';
    case SelectionName2 = 'plenty_property2_selection_name';
    case Mapping2 = 'plenty_property2_mapping';
    case Property = 'plenty_property';
    case Group = 'plenty_property_group';
    case GroupName = 'plenty_property_group_name';
    case GroupOption = 'plenty_property_group_option';
    case Name = 'plenty_property_name';
    case Option = 'plenty_property_option';
    case OptionValue = 'plenty_property_option_value';
    case Selection = 'plenty_property_selection';
    case CharacterGroup = 'plenty_character_group';
    case CharacterGroupName = 'plenty_character_group_name';
    case CharacterItem = 'plenty_character_item';
    case CharacterItemName = 'plenty_character_item_name';
    case CharacterSelection = 'plenty_character_selection';

    public function width(): int
    {
        return match ($this) {
            self::Group2, self::Group, self::CharacterGroupName, self::CharacterItemName => 4,
            self::Selection2, self::Mapping2, self::Option, self::OptionValue, self::Selection, self::CharacterSelection => 5,
            self::Property2, self::GroupOption2, self::Option2, self::Property, self::GroupOption, self::CharacterGroup => 6,
            self::GroupName2, self::Name2, self::SelectionName2, self::GroupName, self::Name => 7,
            self::CharacterItem => 17,
        };
    }

    public function disposition(): string
    {
        return match ($this) {
            self::Property2, self::Group2 => 'map-confirmed-fields-retain-unmapped',
            self::GroupName2, self::GroupOption2, self::Name2, self::Option2, self::Selection2, self::SelectionName2 => 'retain-source-pending-field-verification',
            self::Mapping2 => 'retain-mapping-raw-until-semantics-evidenced',
            self::Property, self::Group, self::GroupName, self::GroupOption, self::Name, self::Option, self::OptionValue, self::Selection => 'archive-v1-project-explicit-parity',
            self::CharacterGroup, self::CharacterGroupName, self::CharacterItem, self::CharacterItemName, self::CharacterSelection => 'preserve-legacy-characteristics-separately',
        };
    }
}
