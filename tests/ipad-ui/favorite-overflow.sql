-- Only for a disposable preview with the app stopped. No edits to existing
-- destinations. Use a fresh test container again after testFavoriteOverflow.
BEGIN IMMEDIATE;
WITH RECURSIVE tiles(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM tiles WHERE n < CASE WHEN :total = 81 THEN 81 ELSE 13 END)
INSERT INTO BrowserSavedRecord(savedId,title,url,spaceId,kind,position,open,history)
SELECT printf('a9c312%026x',n), printf('Tile %02d',n),
       CASE WHEN n = 13 THEN 'https://www.iana.org/help/example-domains'
            ELSE printf('https://example.com/#tile-%02d',n) END,
       spaceId,'favorite',n-1,1,''
FROM tiles CROSS JOIN BrowserSpaceRecord
WHERE (SELECT count(*) FROM BrowserSpaceRecord) = 1
  AND NOT EXISTS (SELECT 1 FROM BrowserSavedRecord);
SELECT changes() AS inserted;
COMMIT;
