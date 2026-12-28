#!/bin/bash
# all.sh <reps> <parallel> <out> [arms] [scenarios] [engines] [ablation]
R=$1; P=$2; export OUT=$3
A=${4:-"cache engine symfony library"}; S=${5:-"base kill dup down tz skew_app skew_host skew_kill pause pause_mid conn gone lost poison claimrace"}; E=${6:-"mysql pgsql"}; B=$7
i=0
for r in $(seq 1 $R); do for s in $S; do for a in $A; do for e in $E; do i=$((i+1)); echo "$a $s $e $r $((10000 + i)) $B"; done; done; done; done | sed "s, *\$,," \
 | xargs -P $P -L 1 php /recipe/harness/run.php >/dev/null 2>/tmp/all.err
echo "done $(wc -l < $OUT) lines; stderr:"; sort /tmp/all.err | uniq -c | head
