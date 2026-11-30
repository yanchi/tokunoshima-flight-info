# Data Model

## OperationStatus（Domain）
提供元の状態値に1対1で対応する列挙。表にない値は `Unrecognised`。状態のキーがない便は null。表示の文言は [contracts/ui.md](contracts/ui.md)。今の `FlightStatus` は、時刻表だけの便の「運航状況未確認」に使い続ける。

## FlightOperation（1便）
| 項目 | 内容 | 必須 | 検証 |
| --- | --- | --- | --- |
| direction | 出発／到着 | ○ | |
| flightNumbers | 便名のリスト | ○ | 1件以上、`FlightNumber` の形式 |
| origin / destination | 空港コード | TKN 側は○、相手側は任意 | TKN 側が `TKN` でなければ失敗 |
| status | `OperationStatus` または null | | |
| scheduledTime / estimatedTime | `HH:MM` | | 形式 |
| summaryJa / textJa | 自由記述の原文 | | |
| generatedAt | `dc:date` | ○ | 取得日（JST）と同じ日。許容を超える未来でない |
| validUntil | `dct:valid` | ○ | |

実績時刻と運航会社は持たない。

## OperationSnapshot（方向ごとに1つ。置き換え、履歴なし）
serviceDate（JST）、direction、fetchedAt（要求の開始時刻、UTC）、operations。

- 置き換えは1トランザクション。保存済みより古い取得では置き換えない。
- 空の応答・検証の失敗では変えない。
- 読み出しは、serviceDate が今日のものだけ。

## OperationAttempt（方向ごとに直近1件）
finishedAt、result（ok / empty / invalid / failed）、count、reason（位置と項目名だけで、値は含めない）、omittedFreeText（社名で表示しない件数）。

## 削除
- `app:operation:prune` と、毎回の取得の最初に、serviceDate が今日でないものを消す。OperationAttempt も、終了した日（JST）が今日でないものは消す（件数は提供元のデータから作った値のため）。
- `app:timetable:purge` は運航情報もすべて消す（FR-022）。

## 方向の表示状態
`disabled` ／ `available`（期限内）／ `none`（当日の保存がない）／ `expired`。読めない場合は `none` と同じ表示にして、例外のクラス名とエラーコードだけを記録する。

## 結び付け（表示時）
対象は当日の盤面で状態が `available` のとき。時刻表の便の便名が、運航情報の `flightNumbers` のどれかと一致し、区間が一致すれば候補。1対1のときだけ結び付ける。それ以外の時刻表の行は「運航状況未確認」、運航情報は別の枠に出す。相手側の空港がない運航情報は、区間の一致を確かめられないので結び付けない。
