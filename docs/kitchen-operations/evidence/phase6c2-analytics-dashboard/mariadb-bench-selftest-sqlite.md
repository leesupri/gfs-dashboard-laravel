| Config | Days | Scope | Median ms | P95 ms | Queries | WI full scans | Figures identical |
|---|---|---|---|---|---|---|---|
| none | 1 | all | 179.4 | 179.4 | 61 | 0 | yes |
| none | 7 | all | 624.3 | 624.3 | 105 | 0 | yes |
| none | 14 | all | 1218.8 | 1218.8 | 149 | 0 | yes |
| none | 30 | all | 2476.3 | 2476.3 | 248 | 0 | yes |
| none | 30 | HOT | 2022.8 | 2022.8 | 232 | 0 | yes |
| none | 31 | all | 2678.5 | 2678.5 | 259 | 0 | yes |
| acknowledged_at | 1 | all | 206.4 | 206.4 | 61 | 0 | yes |
| acknowledged_at | 7 | all | 697.5 | 697.5 | 105 | 0 | yes |
| acknowledged_at | 14 | all | 1300.5 | 1300.5 | 149 | 0 | yes |
| acknowledged_at | 30 | all | 2615.9 | 2615.9 | 248 | 0 | yes |
| acknowledged_at | 30 | HOT | 2037.6 | 2037.6 | 232 | 0 | yes |
| acknowledged_at | 31 | all | 2713.9 | 2713.9 | 259 | 0 | yes |
| prep_started_at | 1 | all | 206.7 | 206.7 | 61 | 0 | yes |
| prep_started_at | 7 | all | 729.2 | 729.2 | 105 | 0 | yes |
| prep_started_at | 14 | all | 1308.2 | 1308.2 | 149 | 0 | yes |
| prep_started_at | 30 | all | 2619.0 | 2619.0 | 248 | 0 | yes |
| prep_started_at | 30 | HOT | 2054.2 | 2054.2 | 232 | 0 | yes |
| prep_started_at | 31 | all | 2718.9 | 2718.9 | 259 | 0 | yes |
| first_ready_at | 1 | all | 202.7 | 202.7 | 61 | 0 | yes |
| first_ready_at | 7 | all | 726.9 | 726.9 | 105 | 0 | yes |
| first_ready_at | 14 | all | 1296.4 | 1296.4 | 149 | 0 | yes |
| first_ready_at | 30 | all | 2657.6 | 2657.6 | 248 | 0 | yes |
| first_ready_at | 30 | HOT | 2066.8 | 2066.8 | 232 | 0 | yes |
| first_ready_at | 31 | all | 2698.4 | 2698.4 | 259 | 0 | yes |
| ready_at | 1 | all | 203.6 | 203.6 | 61 | 0 | yes |
| ready_at | 7 | all | 734.5 | 734.5 | 105 | 0 | yes |
| ready_at | 14 | all | 1319.5 | 1319.5 | 149 | 0 | yes |
| ready_at | 30 | all | 2634.9 | 2634.9 | 248 | 0 | yes |
| ready_at | 30 | HOT | 2101.2 | 2101.2 | 232 | 0 | yes |
| ready_at | 31 | all | 2698.0 | 2698.0 | 259 | 0 | yes |
| all4 | 1 | all | 210.8 | 210.8 | 61 | 0 | yes |
| all4 | 7 | all | 725.2 | 725.2 | 105 | 0 | yes |
| all4 | 14 | all | 1306.6 | 1306.6 | 149 | 0 | yes |
| all4 | 30 | all | 2640.7 | 2640.7 | 248 | 0 | yes |
| all4 | 30 | HOT | 2065.9 | 2065.9 | 232 | 0 | yes |
| all4 | 31 | all | 2764.3 | 2764.3 | 259 | 0 | yes |

| activity() config | Days | Median ms | P95 ms | Queries | WI full scans | Index used | Figures identical |
|---|---|---|---|---|---|---|---|
| none | 1 | 128.6 | 128.6 | 6 | 3 | [] | yes |
| none | 7 | 151.3 | 151.3 | 6 | 3 | [] | yes |
| none | 14 | 204.0 | 204.0 | 6 | 3 | [] | yes |
| none | 30 | 299.9 | 299.9 | 6 | 3 | [] | yes |
| none | 31 | 317.6 | 317.6 | 6 | 3 | [] | yes |
| acknowledged_at | 1 | 85.3 | 85.3 | 6 | 2 | {"kitchen_work_items_acknowledged_at_index":1} | yes |
| acknowledged_at | 7 | 121.1 | 121.1 | 6 | 2 | {"kitchen_work_items_acknowledged_at_index":1} | yes |
| acknowledged_at | 14 | 171.1 | 171.1 | 6 | 2 | {"kitchen_work_items_acknowledged_at_index":1} | yes |
| acknowledged_at | 30 | 281.4 | 281.4 | 6 | 2 | {"kitchen_work_items_acknowledged_at_index":1} | yes |
| acknowledged_at | 31 | 290.7 | 290.7 | 6 | 2 | {"kitchen_work_items_acknowledged_at_index":1} | yes |
| prep_started_at | 1 | 86.8 | 86.8 | 6 | 2 | {"kitchen_work_items_prep_started_at_index":1} | yes |
| prep_started_at | 7 | 117.7 | 117.7 | 6 | 2 | {"kitchen_work_items_prep_started_at_index":1} | yes |
| prep_started_at | 14 | 171.1 | 171.1 | 6 | 2 | {"kitchen_work_items_prep_started_at_index":1} | yes |
| prep_started_at | 30 | 277.5 | 277.5 | 6 | 2 | {"kitchen_work_items_prep_started_at_index":1} | yes |
| prep_started_at | 31 | 301.6 | 301.6 | 6 | 2 | {"kitchen_work_items_prep_started_at_index":1} | yes |
| first_ready_at | 1 | 82.4 | 82.4 | 6 | 2 | {"kitchen_work_items_first_ready_at_index":1} | yes |
| first_ready_at | 7 | 117.7 | 117.7 | 6 | 2 | {"kitchen_work_items_first_ready_at_index":1} | yes |
| first_ready_at | 14 | 174.4 | 174.4 | 6 | 2 | {"kitchen_work_items_first_ready_at_index":1} | yes |
| first_ready_at | 30 | 274.9 | 274.9 | 6 | 2 | {"kitchen_work_items_first_ready_at_index":1} | yes |
| first_ready_at | 31 | 297.6 | 297.6 | 6 | 2 | {"kitchen_work_items_first_ready_at_index":1} | yes |
| ready_at | 1 | 121.8 | 121.8 | 6 | 3 | [] | yes |
| ready_at | 7 | 153.0 | 153.0 | 6 | 3 | [] | yes |
| ready_at | 14 | 207.6 | 207.6 | 6 | 3 | [] | yes |
| ready_at | 30 | 309.6 | 309.6 | 6 | 3 | [] | yes |
| ready_at | 31 | 313.8 | 313.8 | 6 | 3 | [] | yes |
| all4 | 1 | 8.5 | 8.5 | 6 | 0 | {"kitchen_work_items_acknowledged_at_index":1,"kitchen_work_items_prep_started_at_index":1,"kitchen_work_items_first_ready_at_index":1} | yes |
| all4 | 7 | 53.4 | 53.4 | 6 | 0 | {"kitchen_work_items_acknowledged_at_index":1,"kitchen_work_items_prep_started_at_index":1,"kitchen_work_items_first_ready_at_index":1} | yes |
| all4 | 14 | 109.3 | 109.3 | 6 | 0 | {"kitchen_work_items_acknowledged_at_index":1,"kitchen_work_items_prep_started_at_index":1,"kitchen_work_items_first_ready_at_index":1} | yes |
| all4 | 30 | 236.0 | 236.0 | 6 | 0 | {"kitchen_work_items_acknowledged_at_index":1,"kitchen_work_items_prep_started_at_index":1,"kitchen_work_items_first_ready_at_index":1} | yes |
| all4 | 31 | 247.3 | 247.3 | 6 | 0 | {"kitchen_work_items_acknowledged_at_index":1,"kitchen_work_items_prep_started_at_index":1,"kitchen_work_items_first_ready_at_index":1} | yes |

| Config | Index build ms | Index bytes | Insert 20,000 rows ms (median of 5) |
|---|---|---|---|
| none | 0 | [] | 221.8 |
| acknowledged_at | 25 | [] | 254.8 |
| prep_started_at | 30 | [] | 251.9 |
| first_ready_at | 29 | [] | 249.8 |
| ready_at | 29 | [] | 249.7 |
| all4 | 110 | [] | 342.8 |
