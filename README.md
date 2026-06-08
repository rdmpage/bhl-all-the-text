# BHL all the text

Experiments with processing BHL text. The “all” somewhat overstates this, it is based on a subset of BHL content: 218,567 pages from 1,118 items contributed by Museums Victoria.

## Page text URLs

```
SELECT DISTINCT BarCode, ItemID, PageID, SequenceOrder, "item-" || ItemID || "/item-" || ItemID || "-" || PageID || "-" || SUBSTR('0000' || SequenceOrder, -4, 4) || ".txt" AS url
FROM item 
INNER JOIN page USING(ItemID)
WHERE InstitutionName='Museums Victoria'
ORDER BY BarCode, ItemID, CAST(SequenceOrder AS SIGNED);
```

This creates URL stubs to fetch text from the AWS copy of BHL content. Appending the url to `https://bhl-open-data.s3.us-east-2.amazonaws.com/ocr/` will retrieve the OCR text for a page. The code to pad `SequenceOrder` came from https://stackoverflow.com/a/9603175



