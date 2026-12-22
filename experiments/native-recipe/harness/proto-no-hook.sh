#!/bin/bash
# proto-no-hook.sh <reps> <parallel> <out>: the prototype with its failed() hook disabled, in skew_host
F=/app/app/Jobs/ProtoPartition.php; cp $F /tmp/P.orig; trap 'cp /tmp/P.orig $F' EXIT
sed -i 's/public function failed(/public function failedDisabled(/' $F
bash /recipe/harness/all.sh "$1" "$2" "$3" proto skew_host
