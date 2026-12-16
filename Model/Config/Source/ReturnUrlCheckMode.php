<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Punchout2Go\Punchout\Model\ReturnUrl\Validator;

class ReturnUrlCheckMode implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => Validator::MODE_WARN, 'label' => __('Log Only (Recommended)')],
            ['value' => Validator::MODE_ENFORCE, 'label' => __('Enforce')],
            ['value' => Validator::MODE_OFF, 'label' => __('Off')],
        ];
    }
}
