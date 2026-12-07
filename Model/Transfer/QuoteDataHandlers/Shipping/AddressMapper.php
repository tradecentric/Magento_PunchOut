<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model\Transfer\QuoteDataHandlers\Shipping;

/**
 * Builds the address data returned on cart transfer: an allowlist of standard address fields, plus the configured
 * address map. Add fields through the allowedFields or addressMap di.xml arguments.
 *
 * @package Punchout2Go\Punchout\Model\Transfer\QuoteDataHandlers\Shipping
 */
class AddressMapper
{
    /**
     * Standard quote address fields returned on transfer.
     */
    const DEFAULT_ALLOWED_FIELDS = [
        'address_type',
        'customer_address_id',
        'prefix',
        'firstname',
        'middlename',
        'lastname',
        'suffix',
        'company',
        'street',
        'city',
        'region',
        'region_id',
        'region_code',
        'postcode',
        'country_id',
        'telephone',
        'fax',
        'email',
        'vat_id',
    ];

    /**
     * @var array
     */
    protected $addressMap;

    /**
     * @var string[]
     */
    protected $allowedFields;

    /**
     * @var \Punchout2Go\Punchout\Api\LoggerInterface
     */
    protected $logger;

    /**
     * AddressMapper constructor.
     * @param \Punchout2Go\Punchout\Api\LoggerInterface $logger
     * @param array $addressMap
     * @param string[] $allowedFields extra address fields to return, added to DEFAULT_ALLOWED_FIELDS
     */
    public function __construct(
        \Punchout2Go\Punchout\Api\LoggerInterface $logger,
        array $addressMap = [],
        array $allowedFields = []
    ) {
        $this->addressMap = $addressMap;
        $this->allowedFields = array_values(array_unique(array_merge(
            self::DEFAULT_ALLOWED_FIELDS,
            array_values(array_filter($allowedFields, [$this, 'isFieldName']))
        )));
        $this->logger = $logger;
    }

    /**
     * An empty name would make getData() return the whole address record.
     *
     * @param mixed $field
     * @return bool
     */
    private function isFieldName($field): bool
    {
        return is_string($field) && trim($field) !== '';
    }

    /**
     * @param \Magento\Quote\Api\Data\AddressInterface $address
     * @return mixed[]
     */
    public function getAddressData(\Magento\Quote\Api\Data\AddressInterface $address)
    {
        $result = [];
        foreach ($this->allowedFields as $field) {
            $result[$field] = $address->getData($field);
        }

        foreach ($this->addressMap as $destination => $field) {
            if (is_object($field) && ($field instanceof AddressFieldInterface)) {
                $result[$destination] = $field->handle($address);
                continue;
            }
            if (!$this->isFieldName($field)) {
                continue;
            }
            $result[$destination] = $address->getData($field);
        }

        return $result;
    }
}
