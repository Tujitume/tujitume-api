# Worked example: the Appendix A golden numbers

These figures are for team understanding only and are **not approved prices**. They are reproduced exactly by `tests/Feature/Commercial/GoldenExampleTest.php` and `ProposalFlowTest.php`.

## 1. Fully loaded AI cost of one usage unit

`POST /api/v1/commercial/admin/calculator/run` with:

```json
{"cost_components": {"direct_provider": "60.00", "ocr_document_tools": "15.00", "retries_storage_monitoring": "10.00", "billing_support": "15.00"}}
```

| Component | Cost |
|---|---|
| Raw provider | 60.00 |
| OCR and document tools | 15.00 |
| Retries, storage and monitoring | 10.00 |
| Billing and support allocation | 15.00 |
| **Fully loaded cost** | **100.00** |

## 2. Prepaid vs pay-as-you-go

| Rate | Factor | Price | Profit | Markup | Margin |
|---|---|---|---|---|---|
| Prepaid | ×2.00 | 200.00 | 100.00 | 100.0% | **50.0%** |
| PAYG | ×2.25 | 225.00 | 125.00 | 125.0% | **55.6%** |

Markup is not margin:

- markup % = (factor − 1) × 100
- margin % = (1 − 1/factor) × 100

## 3. Credits

1 credit is worth 1.00 USD at the prepaid rate.

| Item | Formula | Result |
|---|---|---|
| Usage with loaded cost 100 | 100 × 2.00 ÷ 1.00 | **200 credits** |
| A 200-credit bundle at ×2.00 | 200 × 1.00 × 2.00/2.00 | **200.00** |
| The same usage billed as PAYG | 200 × (1.00 × 2.25/2.00) = 200 × 1.125 | **225.00** |
| A volume bundle at ×1.75 | 1.00 × 1.75/2.00 per credit | **0.875 per credit**; requires a binding commitment and an approved concession |

## 4. Illustrative proposal and first invoice

| Line | Amount |
|---|---|
| Implementation fee (one time) | 2,500.00 |
| Custom subscription (month 1) | 1,500.00 |
| **First invoice** | **4,000.00** |
| + one prepaid bundle (200 credits) | 4,200.00 |
| or the same extra usage as PAYG | 4,225.00 |

Included AI credits: about 200 credits of customer value each month. The control is administrator approval.

## 5. With KES

An FX snapshot of 129 KES per USD shows on screen as:

```
USD 4,000.00
KES 516,000.00
```

Paying with M-Pesa sends the balance due × the invoice's FX rate, rounded **up** to whole shillings. For example, USD 200.01 × 129 = 25,801.29, so the STK push is for KES 25,802.
