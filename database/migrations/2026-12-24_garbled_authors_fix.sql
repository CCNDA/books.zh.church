-- 書目網作者亂碼批次修正：28 本有站內證據的（Asana 1221814790963843）
-- 依據：同一本書其他來源（基道 logos／天道 tiendao／真哪噠 mezu／宇宙光 cosmiccare）存的作者原文，或同書已有的乾淨作者列。
-- 亂碼來源：以琳商品頁本身就寫著 0x3F「?」（tools/check_elim_author_bytes.py 54 本 54 本 same），不是爬蟲截斷。
-- 做法：books.author 改成證據寫法；亂碼的作者列設 display_hidden = 1（不刪）。亂碼列原本是該位置顯示的代表、乾淨寫法被藏起來的 14 列，改成顯示乾淨那列；亂碼列原本就藏著的 3 列不動。
-- 條件都帶原值（author 用 HEX 比對），重跑 0 列。執行後另跑 php tools/build_search_text.php --book=<各書號>。

-- 78051 「珍妮特.洛克?」→「珍妮特．洛克比」（logos）
UPDATE books SET author = '珍妮特．洛克比', search_text = NULL WHERE book_id = 78051 AND HEX(author) = 'E78F8DE5A6AEE789B92EE6B49BE5858B3F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 81424 AND book_id = 78051 AND person_id = 35571 AND role = 'author' AND HEX(credit_text) = 'E78F8DE5A6AEE789B92EE6B49BE5858B3F' AND display_hidden = 0;
-- 78062 「約書亞.哈里?學」→「約書亞．哈里斯」（logos）
UPDATE books SET author = '約書亞．哈里斯', search_text = NULL WHERE book_id = 78062 AND HEX(author) = 'E7B484E69BB8E4BA9E2EE59388E9878C3FE5ADB8';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 81445 AND book_id = 78062 AND person_id = 35586 AND role = 'author' AND HEX(credit_text) = 'E7B484E69BB8E4BA9E2EE59388E9878C3FE5ADB8' AND display_hidden = 0;
-- 78069 「約書亞.哈理?」→「約書亞．哈里斯」（logos）
UPDATE books SET author = '約書亞．哈里斯', search_text = NULL WHERE book_id = 78069 AND HEX(author) = 'E7B484E69BB8E4BA9E2EE59388E790863F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 81455 AND book_id = 78069 AND person_id = 35595 AND role = 'author' AND HEX(credit_text) = 'E7B484E69BB8E4BA9E2EE59388E790863F' AND display_hidden = 0;
-- 78156 「畢德生著   ?」→「畢德生著」（同書作者列）
UPDATE books SET author = '畢德生著', search_text = NULL WHERE book_id = 78156 AND HEX(author) = 'E795A2E5BEB7E7949FE891972020203F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 147183 AND book_id = 78156 AND person_id = 53827 AND role = 'author' AND HEX(credit_text) = '3F' AND display_hidden = 0;
-- 78186 「愛維萊特.華?」→「愛維萊特．華沁頓」（logos）
UPDATE books SET author = '愛維萊特．華沁頓', search_text = NULL WHERE book_id = 78186 AND HEX(author) = 'E6849BE7B6ADE8908AE789B92EE88FAF3F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 81776 AND book_id = 78186 AND person_id = 35712 AND role = 'author' AND HEX(credit_text) = 'E6849BE7B6ADE8908AE789B92EE88FAF3F' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 123855 AND book_id = 78186 AND person_id = 32511 AND role = 'author' AND HEX(credit_text) = 'E6849BE7B6ADE8908AE789B9EFBC8EE88FAFE6B281E9A093' AND display_hidden = 1;
-- 78268 「史摩利.特倫?」→「史摩利、 特倫德」（logos）
UPDATE books SET author = '史摩利、 特倫德', search_text = NULL WHERE book_id = 78268 AND HEX(author) = 'E58FB2E691A9E588A92EE789B9E580AB3F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 81967 AND book_id = 78268 AND person_id = 35769 AND role = 'author' AND HEX(credit_text) = 'E58FB2E691A9E588A92EE789B9E580AB3F' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 138284 AND book_id = 78268 AND person_id = 51185 AND role = 'author' AND HEX(credit_text) = 'E58FB2E691A9E588A9' AND display_hidden = 1;
-- 78734 「周學信     ?」→「周學信」（logos）
UPDATE books SET author = '周學信', search_text = NULL WHERE book_id = 78734 AND HEX(author) = 'E591A8E5ADB8E4BFA120202020203F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 83180 AND book_id = 78734 AND person_id = 36202 AND role = 'author' AND HEX(credit_text) = 'E591A8E5ADB8E4BFA120202020203F' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 123759 AND book_id = 78734 AND person_id = 16865 AND role = 'author' AND HEX(credit_text) = 'E591A8E5ADB8E4BFA1' AND display_hidden = 1;
-- 78741 「法蘭克.米諾?華」→「法蘭克．米諾斯」（logos）
UPDATE books SET author = '法蘭克．米諾斯', search_text = NULL WHERE book_id = 78741 AND HEX(author) = 'E6B395E898ADE5858B2EE7B1B3E8ABBE3FE88FAF';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 83198 AND book_id = 78741 AND person_id = 36209 AND role = 'author' AND HEX(credit_text) = 'E6B395E898ADE5858B2EE7B1B3E8ABBE3FE88FAF' AND display_hidden = 0;
-- 78787 「史耐達.魯尼?華」→「史耐達、魯尼恩」（logos）
UPDATE books SET author = '史耐達、魯尼恩', search_text = NULL WHERE book_id = 78787 AND HEX(author) = 'E58FB2E88090E981942EE9ADAFE5B0BC3FE88FAF';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 83299 AND book_id = 78787 AND person_id = 36251 AND role = 'author' AND HEX(credit_text) = 'E58FB2E88090E981942EE9ADAFE5B0BC3FE88FAF' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 157882 AND book_id = 78787 AND person_id = 30784 AND role = 'author' AND HEX(credit_text) = 'E58FB2E88090E98194' AND display_hidden = 1;
-- 78806 「傅雪瑞.陸仕?」→「傅雪瑞、陸仕榮」（同書作者列）
UPDATE books SET author = '傅雪瑞、陸仕榮', search_text = NULL WHERE book_id = 78806 AND HEX(author) = 'E58285E99BAAE7919E2EE999B8E4BB953F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 83351 AND book_id = 78806 AND person_id = 36271 AND role = 'author' AND HEX(credit_text) = 'E58285E99BAAE7919E2EE999B8E4BB953F' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 160617 AND book_id = 78806 AND person_id = 55968 AND role = 'author' AND HEX(credit_text) = 'E58285E99BAAE7919E' AND display_hidden = 1;
-- 78881 「安克伯 韋爾?天」→「安克伯.韋爾登 (John Ankerberg&John Weldon)」（tiendao）
UPDATE books SET author = '安克伯.韋爾登 (John Ankerberg&John Weldon)', search_text = NULL WHERE book_id = 78881 AND HEX(author) = 'E5AE89E5858BE4BCAF20E99F8BE788BE3FE5A4A9';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 83524 AND book_id = 78881 AND person_id = 36324 AND role = 'author' AND HEX(credit_text) = 'E5AE89E5858BE4BCAF20E99F8BE788BE3FE5A4A9' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 131684 AND book_id = 78881 AND person_id = 48821 AND role = 'author' AND HEX(credit_text) = 'E5AE89E5858BE4BCAF2EE99F8BE788BEE799BB20284A6F686E20416E6B657262657267264A6F686E2057656C646F6E29' AND display_hidden = 1;
-- 78885 「阿特伯恩.勒?」→「阿特伯恩、勒克」（logos）
UPDATE books SET author = '阿特伯恩、勒克', search_text = NULL WHERE book_id = 78885 AND HEX(author) = 'E998BFE789B9E4BCAFE681A92EE58B923F';
-- 78921 「海波斯.夏基?」→「海波斯、夏基雲、夏雪莉」（logos）
UPDATE books SET author = '海波斯、夏基雲、夏雪莉', search_text = NULL WHERE book_id = 78921 AND HEX(author) = 'E6B5B7E6B3A2E696AF2EE5A48FE59FBA3F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 83636 AND book_id = 78921 AND person_id = 36306 AND role = 'author' AND HEX(credit_text) = 'E6B5B7E6B3A2E696AF2EE5A48FE59FBA3F' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 132119 AND book_id = 78921 AND person_id = 48801 AND role = 'author' AND HEX(credit_text) = 'E6B5B7E6B3A2E696AFEFBC8842696C6C20487962656C7329' AND display_hidden = 1;
-- 78969 「蔡貴恒.崔妙?」→「蔡貴恆、崔妙姍」（logos）
UPDATE books SET author = '蔡貴恆、崔妙姍', search_text = NULL WHERE book_id = 78969 AND HEX(author) = 'E894A1E8B2B4E681922EE5B494E5A6993F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 83727 AND book_id = 78969 AND person_id = 36379 AND role = 'author' AND HEX(credit_text) = 'E894A1E8B2B4E681922EE5B494E5A6993F' AND display_hidden = 0;
-- 78989 「阿特伯恩.史?天」→「史特加、阿特伯恩」（logos）
UPDATE books SET author = '史特加、阿特伯恩', search_text = NULL WHERE book_id = 78989 AND HEX(author) = 'E998BFE789B9E4BCAFE681A92EE58FB23FE5A4A9';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 83759 AND book_id = 78989 AND person_id = 36387 AND role = 'author' AND HEX(credit_text) = 'E998BFE789B9E4BCAFE681A92EE58FB23FE5A4A9' AND display_hidden = 0;
-- 79035 「皮爾.拉里莫?」→「比爾．皮爾，拉里莫爾」（logos）
UPDATE books SET author = '比爾．皮爾，拉里莫爾', search_text = NULL WHERE book_id = 79035 AND HEX(author) = 'E79AAEE788BE2EE68B89E9878CE88EAB3F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 83854 AND book_id = 79035 AND person_id = 36417 AND role = 'author' AND HEX(credit_text) = 'E79AAEE788BE2EE68B89E9878CE88EAB3F' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 132209 AND book_id = 79035 AND person_id = 48997 AND role = 'author' AND HEX(credit_text) = 'E79AAEE788BEEFBC8857696C6C69616D2043617272205065656CEFBC89' AND display_hidden = 1;
-- 79126 「史帝夫.瑞比?」→「史帝夫．瑞比及蘿依．瑞比」（logos）
UPDATE books SET author = '史帝夫．瑞比及蘿依．瑞比', search_text = NULL WHERE book_id = 79126 AND HEX(author) = 'E58FB2E5B89DE5A4AB2EE7919EE6AF943F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 84032 AND book_id = 79126 AND person_id = 36485 AND role = 'author' AND HEX(credit_text) = 'E58FB2E5B89DE5A4AB2EE7919EE6AF943F' AND display_hidden = 0;
-- 79530 「彼得.史卡吉?」→「彼得．史卡吉羅」（logos）
UPDATE books SET author = '彼得．史卡吉羅', search_text = NULL WHERE book_id = 79530 AND HEX(author) = 'E5BDBCE5BE972EE58FB2E58DA1E590893F';
-- 79912 「彼得.赫爾德?」→「彼得‧赫爾德林（Peter Hartling）」（cosmic）
UPDATE books SET author = '彼得‧赫爾德林（Peter Hartling）', search_text = NULL WHERE book_id = 79912 AND HEX(author) = 'E5BDBCE5BE972EE8B5ABE788BEE5BEB73F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 85626 AND book_id = 79912 AND person_id = 36993 AND role = 'author' AND HEX(credit_text) = 'E5BDBCE5BE972EE8B5ABE788BEE5BEB73F' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 110611 AND book_id = 79912 AND person_id = 44508 AND role = 'author' AND HEX(credit_text) = 'E5BDBCE5BE97E280A7E8B5ABE788BEE5BEB7E69E97EFBC88506574657220486172746C696E67EFBC89' AND display_hidden = 1;
-- 79921 「彼得.赫爾德?」→「彼得‧赫爾德林」（mezu）
UPDATE books SET author = '彼得‧赫爾德林', search_text = NULL WHERE book_id = 79921 AND HEX(author) = 'E5BDBCE5BE972EE8B5ABE788BEE5BEB73F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 85637 AND book_id = 79921 AND person_id = 36993 AND role = 'author' AND HEX(credit_text) = 'E5BDBCE5BE972EE8B5ABE788BEE5BEB73F' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 110659 AND book_id = 79921 AND person_id = 44508 AND role = 'author' AND HEX(credit_text) = 'E5BDBCE5BE97E280A7E8B5ABE788BEE5BEB7E69E97EFBC88506574657220486172746C696E67EFBC89' AND display_hidden = 1;
-- 79922 「辛西亞.勞倫?」→「辛西亞．勞倫特」（logos）
UPDATE books SET author = '辛西亞．勞倫特', search_text = NULL WHERE book_id = 79922 AND HEX(author) = 'E8BE9BE8A5BFE4BA9E2EE58B9EE580AB3F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 85639 AND book_id = 79922 AND person_id = 37000 AND role = 'author' AND HEX(credit_text) = 'E8BE9BE8A5BFE4BA9E2EE58B9EE580AB3F' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 112408 AND book_id = 79922 AND person_id = 44520 AND role = 'author' AND HEX(credit_text) = 'E8BE9BE8A5BFE4BA9EE280A7E58B9EE580ABE789B9EFBC8843796E746869612052796C616E74EFBC89' AND display_hidden = 1;
-- 79957 「伊利莎伯.喬?基」→「伊利莎伯．喬治」（logos）
UPDATE books SET author = '伊利莎伯．喬治', search_text = NULL WHERE book_id = 79957 AND HEX(author) = 'E4BC8AE588A9E88E8EE4BCAF2EE596AC3FE59FBA';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 85718 AND book_id = 79957 AND person_id = 37031 AND role = 'author' AND HEX(credit_text) = 'E4BC8AE588A9E88E8EE4BCAF2EE596AC3FE59FBA' AND display_hidden = 0;
-- 79971 「邱清萍.劉秀?」→「邱清萍、劉秀嫻、吳淑儀」（cosmic）
UPDATE books SET author = '邱清萍、劉秀嫻、吳淑儀', search_text = NULL WHERE book_id = 79971 AND HEX(author) = 'E982B1E6B885E8908D2EE58A89E7A7803F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 85751 AND book_id = 79971 AND person_id = 37040 AND role = 'author' AND HEX(credit_text) = 'E982B1E6B885E8908D2EE58A89E7A7803F' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 112010 AND book_id = 79971 AND person_id = 18350 AND role = 'author' AND HEX(credit_text) = 'E982B1E6B885E8908D' AND display_hidden = 1;
-- 79979 「約翰.浦禮查?」→「約翰．普禮查特」（logos）
UPDATE books SET author = '約翰．普禮查特', search_text = NULL WHERE book_id = 79979 AND HEX(author) = 'E7B484E7BFB02EE6B5A6E7A6AEE69FA53F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 85766 AND book_id = 79979 AND person_id = 37046 AND role = 'author' AND HEX(credit_text) = 'E7B484E7BFB02EE6B5A6E7A6AEE69FA53F' AND display_hidden = 0;
-- 80022 「何美意.常婉?」→「何美意、常琬瑤」（logos）
UPDATE books SET author = '何美意、常琬瑤', search_text = NULL WHERE book_id = 80022 AND HEX(author) = 'E4BD95E7BE8EE6848F2EE5B8B8E5A9893F';
-- 80598 「詹姆斯.路卡?」→「詹姆斯．路卡斯」（logos）
UPDATE books SET author = '詹姆斯．路卡斯', search_text = NULL WHERE book_id = 80598 AND HEX(author) = 'E8A9B9E5A786E696AF2EE8B7AFE58DA13F';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 87386 AND book_id = 80598 AND person_id = 37528 AND role = 'author' AND HEX(credit_text) = 'E8A9B9E5A786E696AF2EE8B7AFE58DA13F' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 139221 AND book_id = 80598 AND person_id = 51472 AND role = 'author' AND HEX(credit_text) = 'E8A9B9E5A786E696AFEFBC8EE8B7AFE58DA1E696AF' AND display_hidden = 1;
-- 80931 「曾慶?>」→「曾慶豹」（同書作者列）
UPDATE books SET author = '曾慶豹', search_text = NULL WHERE book_id = 80931 AND HEX(author) = 'E69BBEE685B63F3E';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 88564 AND book_id = 80931 AND person_id = 37762 AND role = 'author' AND HEX(credit_text) = 'E69BBEE685B63F3E' AND display_hidden = 0;
UPDATE book_persons SET display_hidden = 0 WHERE book_person_id = 104677 AND book_id = 80931 AND person_id = 18529 AND role = 'author' AND HEX(credit_text) = 'E69BBEE685B6E8B1B9' AND display_hidden = 1;
-- 81975 「金.赫朽?埃克特」→「金．蓋恩斯．埃克特」（logos）
UPDATE books SET author = '金．蓋恩斯．埃克特', search_text = NULL WHERE book_id = 81975 AND HEX(author) = 'E987912EE8B5ABE69CBD3FE59F83E5858BE789B9';
UPDATE book_persons SET display_hidden = 1 WHERE book_person_id = 92558 AND book_id = 81975 AND person_id = 39077 AND role = 'author' AND HEX(credit_text) = 'E987912EE8B5ABE69CBD3FE59F83E5858BE789B9' AND display_hidden = 0;

SELECT 'after_fixed', COUNT(*) FROM books WHERE book_id IN (78051,78062,78069,78156,78186,78268,78734,78741,78787,78806,78881,78885,78921,78969,78989,79035,79126,79530,79912,79921,79922,79957,79971,79979,80022,80598,80931,81975) AND author NOT LIKE '%?%';
SELECT 'after_hidden', COUNT(*) FROM book_persons WHERE book_id IN (78051,78062,78069,78156,78186,78268,78734,78741,78787,78806,78881,78885,78921,78969,78989,79035,79126,79530,79912,79921,79922,79957,79971,79979,80022,80598,80931,81975) AND role = 'author' AND display_hidden = 1 AND credit_text LIKE '%?%';
SELECT 'after_visible_clean_authors_per_book_min', MIN(n) FROM (SELECT book_id, COUNT(*) n FROM book_persons WHERE book_id IN (78051,78062,78069,78156,78186,78268,78734,78741,78787,78806,78881,78885,78921,78969,78989,79035,79126,79530,79912,79921,79922,79957,79971,79979,80022,80598,80931,81975) AND role = 'author' AND display_hidden = 0 GROUP BY book_id) t;
SELECT 'books_with_no_visible_author', COUNT(*) FROM books b WHERE b.book_id IN (78051,78062,78069,78156,78186,78268,78734,78741,78787,78806,78881,78885,78921,78969,78989,79035,79126,79530,79912,79921,79922,79957,79971,79979,80022,80598,80931,81975) AND NOT EXISTS (SELECT 1 FROM book_persons bp WHERE bp.book_id = b.book_id AND bp.role = 'author' AND bp.display_hidden = 0);
