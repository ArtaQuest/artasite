# Astronomical season of birth and joint multi-head classifier — RESULTS

## Present-class evaluation — completed baselines

Work was wrapped up on 2027-01-01 at about 18:05 (UTC+3) to prioritize a separate phasor-tuning project. The restricted-class joint training runs had not finished. The previously completed v4 joint-model results are retained below and use the earlier class sets.

The fresh snapshot contains 14,428 people: train 11,882 (5,941 M / 5,941 F), validation 950, frozen test 1,596. Official v5 became available afterward; its successful retry has 12,594 balanced training people. The v5 joint model is the current training run and includes the present-class rules and the Track B regression head.

Each classification head keeps classes with at least 30 training people and at least 10 test people. Other labels are masked for that head. Chance = 1/K_present. Best non-face baseline is the highest test balanced accuracy among majority, first-name, birth-year, birth-date and gender baselines on the same restricted set; it excludes the gender label for predicting gender. p is the permutation p-value of the listed frozen face model.

### New mixed-gender snapshot

| Head | K_present | Frozen face probe | Balanced acc. | 95% CI | Chance | Best non-face baseline | p | q |
|---|---|---|---|---|---|---|---|---|
| Gender | 2 | ArcFace (buffalo_l) | 74.81% | [72.74, 76.94] | 50.00% | First name (top 500): 62.03% | 0.0005 | 0.0015 |
| Season, hemisphere-aware | 4 | ArcFace (buffalo_l) | 25.31% | [23.22, 27.36] | 25.00% | Birth year + month + day: 84.30% | 0.3953 | 0.5930 |
| Season, no flip (secondary) | 4 | ArcFace (buffalo_l) | 26.35% | [24.15, 28.54] | 25.00% | Birth year + month + day: 90.62% | 0.1074 | 0.1612 |
| Day number | 9 | ArcFace (buffalo_l) | 11.73% | [10.20, 13.23] | 11.11% | Birth year + month + day: 100.00% | 0.2069 | 0.4655 |
| Sidereal Sun | 12 | ArcFace (buffalo_l) | 8.61% | [7.25, 10.04] | 8.33% | Birth year + month + day: 61.18% | 0.3508 | 0.3947 |
| Life Path | 9 | ArcFace (buffalo_l) | 10.98% | [9.55, 12.51] | 11.11% | Full date lookup: 51.13% | 0.5362 | 0.6894 |
| Sidereal Moon | 12 | ArcFace (buffalo_l) | 8.55% | [7.19, 10.04] | 8.33% | Full date lookup: 45.82% | 0.3758 | 0.5637 |
| Sidereal Mercury | 12 | ArcFace (buffalo_l) | 10.95% | [9.50, 12.56] | 8.33% | Birth year + month lookup: 71.37% | 0.0005 | 0.0007 |
| Sidereal Venus | 12 | ArcFace (buffalo_l) | 8.47% | [7.09, 9.89] | 8.33% | Birth year + month lookup: 76.58% | 0.4248 | 0.4779 |
| Sidereal Mars | 12 | ArcFace (buffalo_l) | 8.63% | [7.28, 10.02] | 8.33% | Birth year + month lookup: 82.89% | 0.3368 | 0.3789 |
| Sidereal Jupiter | 12 | ArcFace (buffalo_l) | 9.85% | [8.34, 11.32] | 8.33% | Birth year + month lookup: 95.32% | 0.0200 | 0.0360 |
| Sidereal Saturn | 12 | ArcFace (buffalo_l) | 13.92% | [12.30, 15.70] | 8.33% | Birth year + month lookup: 96.08% | 0.0005 | 0.0006 |
| Sidereal Uranus | 12 | ArcFace (buffalo_l) | 24.52% | [21.95, 27.17] | 8.33% | Birth year + month lookup: 94.88% | 0.0005 | 0.0006 |
| Sidereal Neptune | 8 | ArcFace (buffalo_l) | 42.58% | [37.86, 47.36] | 12.50% | Birth year + month: 96.54% | 0.0005 | 0.0006 |
| Sidereal Pluto | 7 | ArcFace (buffalo_l) | 44.40% | [40.95, 48.04] | 14.29% | Birth year + month + day: 97.13% | 0.0005 | 0.0006 |
| Sidereal Rahu | 12 | ArcFace (buffalo_l) | 8.68% | [7.37, 9.98] | 8.33% | Birth year + month lookup: 97.67% | 0.3048 | 0.3430 |
| Occupation | 12 | ArcFace (buffalo_l) | 32.47% | [28.08, 37.26] | 8.33% | Birth year: 18.79% | 0.0005 | 0.0006 |

Retained classes, with training / test counts:

| Head | K_present | Chance | Retained classes (train / test) | Dropped | Masked (train / val / test) | Majority | Birth year lookup | Birth year + month lookup |
|---|---|---|---|---|---|---|---|---|
| Gender | 2 | 50.00% | F (5941 / 798), M (5941 / 798) | none | 0 / 0 / 0 | 50.00% | 50.06% | 50.31% |
| Season, hemisphere-aware | 4 | 25.00% | spring (2963 / 400), summer (3033 / 414), autumn (2975 / 407), winter (2863 / 375) | none | 0 / 0 / 0 | 25.00% | 26.01% | 81.96% |
| Season, no flip (secondary) | 4 | 25.00% | spring (2969 / 394), summer (3046 / 409), autumn (2969 / 413), winter (2850 / 380) | none | 0 / 0 / 0 | 25.00% | 26.68% | 87.32% |
| Day number | 9 | 11.11% | 1 (1671 / 209), 2 (1489 / 193), 3 (1461 / 211), 4 (1363 / 191), 5 (1157 / 151), 6 (1171 / 131), 7 (1147 / 178), 8 (1235 / 170), 9 (1140 / 162) | none | 0 / 0 / 0 | 11.11% | 11.55% | 10.74% |
| Sidereal Sun | 12 | 8.33% | Aries (1019 / 135), Taurus (965 / 125), Gemini (1026 / 154), Cancer (987 / 110), Leo (1012 / 149), Virgo (1112 / 118), Libra (966 / 152), Scorpio (938 / 136), Sagittarius (976 / 134), Capricorn (921 / 121), Aquarius (936 / 133), Pisces (976 / 129) | none | 0 / 0 / 0 | 8.33% | 9.45% | 49.94% |
| Life Path | 9 | 11.11% | 1 (1301 / 152), 2 (1349 / 182), 3 (1383 / 178), 4 (1306 / 167), 5 (1334 / 191), 6 (1277 / 181), 7 (1318 / 168), 8 (1279 / 183), 9 (1287 / 194) | none | 0 / 0 / 0 | 11.11% | 11.48% | 11.15% |
| Sidereal Moon | 12 | 8.33% | Aries (980 / 141), Taurus (932 / 137), Gemini (1008 / 146), Cancer (983 / 128), Leo (962 / 126), Virgo (1009 / 133), Libra (942 / 136), Scorpio (1004 / 117), Sagittarius (968 / 135), Capricorn (1026 / 124), Aquarius (977 / 132), Pisces (1043 / 141) | none | 0 / 0 / 0 | 8.33% | 8.59% | 11.30% |
| Sidereal Mercury | 12 | 8.33% | Aries (901 / 129), Taurus (874 / 120), Gemini (895 / 102), Cancer (912 / 129), Leo (1033 / 127), Virgo (1116 / 142), Libra (1071 / 155), Scorpio (1059 / 152), Sagittarius (1063 / 139), Capricorn (975 / 143), Aquarius (1019 / 132), Pisces (916 / 126) | none | 0 / 0 / 0 | 8.33% | 18.34% | 71.37% |
| Sidereal Venus | 12 | 8.33% | Aries (856 / 127), Taurus (1071 / 136), Gemini (987 / 137), Cancer (954 / 140), Leo (1110 / 151), Virgo (822 / 113), Libra (1218 / 141), Scorpio (889 / 122), Sagittarius (859 / 139), Capricorn (1091 / 129), Aquarius (849 / 125), Pisces (1128 / 136) | none | 0 / 0 / 0 | 8.33% | 20.72% | 76.58% |
| Sidereal Mars | 12 | 8.33% | Aries (922 / 135), Taurus (901 / 139), Gemini (1078 / 132), Cancer (1116 / 130), Leo (1205 / 163), Virgo (1083 / 162), Libra (1073 / 151), Scorpio (982 / 122), Sagittarius (965 / 122), Capricorn (796 / 101), Aquarius (818 / 106), Pisces (895 / 133) | none | 0 / 0 / 0 | 8.33% | 26.51% | 82.89% |
| Sidereal Jupiter | 12 | 8.33% | Aries (894 / 110), Taurus (1011 / 163), Gemini (1104 / 135), Cancer (1087 / 161), Leo (1070 / 158), Virgo (1036 / 138), Libra (1026 / 137), Scorpio (1013 / 131), Sagittarius (948 / 114), Capricorn (1024 / 124), Aquarius (880 / 103), Pisces (741 / 122) | none | 0 / 0 / 0 | 8.33% | 71.66% | 95.32% |
| Sidereal Saturn | 12 | 8.33% | Aries (1192 / 155), Taurus (1222 / 170), Gemini (1062 / 181), Cancer (757 / 118), Leo (687 / 105), Virgo (678 / 100), Libra (722 / 100), Scorpio (923 / 108), Sagittarius (1089 / 138), Capricorn (1080 / 125), Aquarius (1246 / 145), Pisces (1176 / 151) | none | 0 / 0 / 0 | 8.33% | 83.79% | 96.08% |
| Sidereal Uranus | 12 | 8.33% | Aries (211 / 25), Taurus (288 / 38), Gemini (334 / 51), Cancer (393 / 53), Leo (542 / 73), Virgo (743 / 83), Libra (941 / 111), Scorpio (1473 / 169), Sagittarius (2204 / 262), Capricorn (2789 / 370), Aquarius (1663 / 300), Pisces (253 / 61) | none | 0 / 0 / 0 | 8.33% | 91.99% | 94.88% |
| Sidereal Neptune | 8 | 12.50% | Cancer (150 / 13), Leo (333 / 37), Virgo (590 / 82), Libra (1016 / 140), Scorpio (1854 / 218), Sagittarius (3867 / 450), Capricorn (3892 / 603), Aquarius (132 / 53) | Aries, Taurus, Gemini, Pisces | 0 / 0 / 0 | 12.50% | 96.04% | 94.22% |
| Sidereal Pluto | 7 | 14.29% | Gemini (307 / 33), Cancer (789 / 103), Leo (1141 / 159), Virgo (1702 / 192), Libra (3073 / 366), Scorpio (4351 / 605), Sagittarius (470 / 136) | Aries, Taurus, Capricorn, Aquarius, Pisces | 1 / 0 / 2 | 14.29% | 94.43% | 96.00% |
| Sidereal Rahu | 12 | 8.33% | Aries (1072 / 157), Taurus (1119 / 164), Gemini (1090 / 157), Cancer (1105 / 137), Leo (1055 / 138), Virgo (986 / 114), Libra (944 / 113), Scorpio (908 / 125), Sagittarius (871 / 110), Capricorn (839 / 113), Aquarius (914 / 143), Pisces (931 / 125) | none | 0 / 0 / 0 | 8.33% | 83.02% | 97.67% |
| Occupation | 12 | 8.33% | Social Media Star (3694 / 530), Actor (TV) (1566 / 287), Singer/Rapper (1271 / 187), Actor (movie) (996 / 155), Soccer player (415 / 58), Model (328 / 35), Reality star (248 / 36), Politician (186 / 15), Tv show host (176 / 16), Football player (162 / 17), Basketball player (151 / 22), Comedian (129 / 10) | Actor (soap), Writer, Blogger, Dancer | 419 / 30 / 30 | 8.33% | 13.46% | 12.17% |

### Old cleaned female set

| Head | K_present | Frozen face probe | Balanced acc. | 95% CI | Chance | Best non-face baseline | p | q |
|---|---|---|---|---|---|---|---|---|
| Season, hemisphere-aware | 4 | buffalo_l | 25.01% | [23.11, 27.03] | 25.00% | Birth year + month + day: 79.97% | 0.4938 | 0.6348 |
| Season, hemisphere-aware | 4 | SigLIP2 SO400M | 25.73% | [23.63, 27.77] | 25.00% | Birth year + month + day: 79.97% | 0.2194 | 0.3949 |
| Season, no flip (secondary) | 4 | buffalo_l | 24.66% | [22.72, 26.66] | 25.00% | Birth year + month + day: 89.98% | 0.6227 | 0.7736 |
| Season, no flip (secondary) | 4 | SigLIP2 SO400M | 25.45% | [23.51, 27.47] | 25.00% | Birth year + month + day: 89.98% | 0.3143 | 0.5658 |
| Day number | 9 | buffalo_l | 10.75% | [9.35, 12.27] | 11.11% | Birth year + month + day: 100.00% | 0.6787 | 0.7635 |
| Day number | 9 | SigLIP2 SO400M | 12.28% | [10.80, 13.76] | 11.11% | Birth year + month + day: 100.00% | 0.0665 | 0.1409 |
| Sidereal Sun | 12 | buffalo_l | 8.62% | [7.38, 9.90] | 8.33% | Full date lookup: 66.64% | 0.3178 | 0.5721 |
| Sidereal Sun | 12 | SigLIP2 SO400M | 7.92% | [6.76, 9.14] | 8.33% | Full date lookup: 66.64% | 0.7406 | 0.9325 |
| Life Path | 9 | buffalo_l | 12.53% | [10.99, 14.02] | 11.11% | Full date lookup: 69.67% | 0.0330 | 0.0990 |
| Life Path | 9 | SigLIP2 SO400M | 11.30% | [9.83, 12.73] | 11.11% | Full date lookup: 69.67% | 0.4103 | 0.4813 |
| Sidereal Moon | 12 | buffalo_l | 9.42% | [8.15, 10.79] | 8.33% | Full date lookup: 62.22% | 0.0495 | 0.1484 |
| Sidereal Moon | 12 | SigLIP2 SO400M | 8.32% | [7.08, 9.63] | 8.33% | Full date lookup: 62.22% | 0.5162 | 0.6437 |
| Sidereal Mercury | 12 | buffalo_l | 8.03% | [6.79, 9.26] | 8.33% | Birth year + month lookup: 72.01% | 0.6642 | 0.6642 |
| Sidereal Mercury | 12 | SigLIP2 SO400M | 8.58% | [7.38, 9.92] | 8.33% | Birth year + month lookup: 72.01% | 0.3603 | 0.4633 |
| Sidereal Venus | 12 | buffalo_l | 8.71% | [7.38, 10.03] | 8.33% | Birth year + month lookup: 77.37% | 0.2919 | 0.3388 |
| Sidereal Venus | 12 | SigLIP2 SO400M | 8.59% | [7.28, 9.91] | 8.33% | Birth year + month lookup: 77.37% | 0.3348 | 0.3388 |
| Sidereal Mars | 12 | buffalo_l | 9.58% | [8.26, 10.97] | 8.33% | Birth year + month lookup: 84.40% | 0.0335 | 0.0430 |
| Sidereal Mars | 12 | SigLIP2 SO400M | 9.05% | [7.70, 10.43] | 8.33% | Birth year + month lookup: 84.40% | 0.1264 | 0.1422 |
| Sidereal Jupiter | 12 | buffalo_l | 7.72% | [6.50, 9.02] | 8.33% | Birth year + month lookup: 97.59% | 0.8201 | 0.8201 |
| Sidereal Jupiter | 12 | SigLIP2 SO400M | 9.41% | [8.01, 10.83] | 8.33% | Birth year + month lookup: 97.59% | 0.0545 | 0.0700 |
| Sidereal Saturn | 12 | buffalo_l | 15.28% | [13.66, 16.95] | 8.33% | Birth year + month lookup: 97.27% | 0.0005 | 0.0006 |
| Sidereal Saturn | 12 | SigLIP2 SO400M | 19.27% | [17.58, 21.01] | 8.33% | Birth year + month lookup: 97.27% | 0.0005 | 0.0006 |
| Sidereal Uranus | 12 | buffalo_l | 33.10% | [29.58, 36.51] | 8.33% | Birth year + month lookup: 97.41% | 0.0005 | 0.0005 |
| Sidereal Uranus | 12 | SigLIP2 SO400M | 43.89% | [40.48, 47.26] | 8.33% | Birth year + month lookup: 97.41% | 0.0005 | 0.0005 |
| Sidereal Neptune | 8 | buffalo_l | 55.31% | [50.13, 60.13] | 12.50% | Birth year: 96.98% | 0.0005 | 0.0005 |
| Sidereal Neptune | 8 | SigLIP2 SO400M | 65.36% | [60.70, 69.59] | 12.50% | Birth year: 96.98% | 0.0005 | 0.0005 |
| Sidereal Pluto | 7 | buffalo_l | 57.15% | [53.42, 60.53] | 14.29% | Birth year + month: 98.05% | 0.0005 | 0.0005 |
| Sidereal Pluto | 7 | SigLIP2 SO400M | 69.57% | [66.14, 72.62] | 14.29% | Birth year + month: 98.05% | 0.0005 | 0.0005 |
| Sidereal Rahu | 12 | buffalo_l | 9.88% | [8.54, 11.19] | 8.33% | Birth year + month lookup: 98.39% | 0.0115 | 0.0129 |
| Sidereal Rahu | 12 | SigLIP2 SO400M | 11.85% | [10.38, 13.36] | 8.33% | Birth year + month lookup: 98.39% | 0.0005 | 0.0006 |
| Occupation | 17 | buffalo_l | 22.05% | [18.54, 25.75] | 5.88% | Birth year: 16.12% | 0.0005 | 0.0006 |
| Occupation | 17 | SigLIP2 SO400M | 38.60% | [34.84, 42.31] | 5.88% | Birth year: 16.12% | 0.0005 | 0.0006 |

Retained classes, with training / test counts:

| Head | K_present | Chance | Retained classes (train / test) | Dropped | Masked (train / val / test) | Majority | Birth year lookup | Birth year + month lookup |
|---|---|---|---|---|---|---|---|---|
| Season, hemisphere-aware | 4 | 25.00% | spring (5443 / 444), summer (5571 / 518), autumn (5342 / 428), winter (5172 / 419) | none | 0 / 0 / 0 | 25.00% | 23.93% | 78.96% |
| Season, no flip (secondary) | 4 | 25.00% | spring (5466 / 450), summer (5656 / 503), autumn (5319 / 422), winter (5087 / 434) | none | 0 / 0 / 0 | 25.00% | 24.45% | 88.06% |
| Day number | 9 | 11.11% | 1 (3105 / 183), 2 (2785 / 198), 3 (2815 / 199), 4 (2397 / 206), 5 (2161 / 201), 6 (2043 / 202), 7 (2018 / 204), 8 (2080 / 209), 9 (2124 / 207) | none | 0 / 0 / 0 | 11.11% | 11.98% | 13.25% |
| Sidereal Sun | 12 | 8.33% | Aries (1854 / 146), Taurus (1828 / 146), Gemini (1886 / 167), Cancer (1892 / 171), Leo (1849 / 155), Virgo (1938 / 151), Libra (1798 / 129), Scorpio (1689 / 154), Sagittarius (1613 / 135), Capricorn (1700 / 162), Aquarius (1751 / 133), Pisces (1730 / 160) | none | 0 / 0 / 0 | 8.33% | 7.56% | 54.70% |
| Life Path | 9 | 11.11% | 1 (2409 / 214), 2 (2361 / 209), 3 (2477 / 216), 4 (2426 / 189), 5 (2351 / 196), 6 (2368 / 183), 7 (2365 / 209), 8 (2398 / 190), 9 (2373 / 203) | none | 0 / 0 / 0 | 11.11% | 11.91% | 12.89% |
| Sidereal Moon | 12 | 8.33% | Aries (1783 / 142), Taurus (1709 / 152), Gemini (1785 / 144), Cancer (1817 / 156), Leo (1794 / 159), Virgo (1720 / 162), Libra (1757 / 159), Scorpio (1796 / 148), Sagittarius (1840 / 158), Capricorn (1820 / 144), Aquarius (1875 / 149), Pisces (1832 / 136) | none | 0 / 0 / 0 | 8.33% | 8.49% | 9.66% |
| Sidereal Mercury | 12 | 8.33% | Aries (1651 / 127), Taurus (1610 / 133), Gemini (1642 / 139), Cancer (1733 / 157), Leo (1910 / 169), Virgo (1987 / 156), Libra (1949 / 149), Scorpio (1910 / 162), Sagittarius (1808 / 168), Capricorn (1862 / 153), Aquarius (1813 / 147), Pisces (1653 / 149) | none | 0 / 0 / 0 | 8.33% | 16.91% | 72.01% |
| Sidereal Venus | 12 | 8.33% | Aries (1563 / 124), Taurus (1989 / 161), Gemini (1809 / 141), Cancer (1723 / 156), Leo (2168 / 165), Virgo (1498 / 124), Libra (2168 / 164), Scorpio (1491 / 148), Sagittarius (1608 / 130), Capricorn (1947 / 175), Aquarius (1456 / 150), Pisces (2108 / 171) | none | 0 / 0 / 0 | 8.33% | 21.97% | 77.37% |
| Sidereal Mars | 12 | 8.33% | Aries (1556 / 154), Taurus (1805 / 133), Gemini (1931 / 171), Cancer (2024 / 162), Leo (2191 / 180), Virgo (2066 / 199), Libra (1977 / 160), Scorpio (1737 / 145), Sagittarius (1714 / 133), Capricorn (1388 / 117), Aquarius (1543 / 137), Pisces (1596 / 118) | none | 0 / 0 / 0 | 8.33% | 26.92% | 84.40% |
| Sidereal Jupiter | 12 | 8.33% | Aries (1588 / 132), Taurus (1893 / 145), Gemini (1941 / 151), Cancer (1982 / 173), Leo (2044 / 166), Virgo (1925 / 185), Libra (1896 / 181), Scorpio (1815 / 160), Sagittarius (1794 / 141), Capricorn (1784 / 147), Aquarius (1528 / 121), Pisces (1338 / 107) | none | 0 / 0 / 0 | 8.33% | 72.03% | 97.59% |
| Sidereal Saturn | 12 | 8.33% | Aries (2141 / 171), Taurus (2169 / 167), Gemini (1731 / 148), Cancer (1198 / 122), Leo (1182 / 103), Virgo (1274 / 127), Libra (1372 / 117), Scorpio (1794 / 168), Sagittarius (2047 / 156), Capricorn (2092 / 177), Aquarius (2367 / 189), Pisces (2161 / 164) | none | 0 / 0 / 0 | 8.33% | 82.63% | 97.27% |
| Sidereal Uranus | 12 | 8.33% | Aries (250 / 25), Taurus (364 / 47), Gemini (472 / 42), Cancer (595 / 66), Leo (793 / 65), Virgo (1195 / 112), Libra (1641 / 154), Scorpio (3059 / 276), Sagittarius (4637 / 385), Capricorn (5340 / 383), Aquarius (2819 / 230), Pisces (363 / 24) | none | 0 / 0 / 0 | 8.33% | 91.71% | 97.41% |
| Sidereal Neptune | 8 | 12.50% | Cancer (188 / 15), Leo (392 / 34), Virgo (790 / 84), Libra (1492 / 141), Scorpio (3207 / 295), Sagittarius (8056 / 685), Capricorn (7180 / 543), Aquarius (223 / 12) | Aries, Taurus, Gemini, Pisces | 0 / 0 / 0 | 12.50% | 96.38% | 94.16% |
| Sidereal Pluto | 7 | 14.29% | Gemini (381 / 29), Cancer (1033 / 104), Leo (1674 / 159), Virgo (2972 / 276), Libra (6525 / 557), Scorpio (8165 / 612), Sagittarius (777 / 72) | Aries, Taurus, Capricorn, Aquarius, Pisces | 1 / 0 / 0 | 14.29% | 94.90% | 96.39% |
| Sidereal Rahu | 12 | 8.33% | Aries (1822 / 158), Taurus (2063 / 177), Gemini (2030 / 169), Cancer (1927 / 160), Leo (1915 / 149), Virgo (1819 / 137), Libra (1694 / 154), Scorpio (1714 / 141), Sagittarius (1623 / 150), Capricorn (1601 / 123), Aquarius (1669 / 148), Pisces (1651 / 143) | none | 0 / 0 / 0 | 8.33% | 85.44% | 98.39% |
| Occupation | 17 | 5.88% | Social Media Star (8023 / 597), Actor (TV) (2735 / 248), Singer/Rapper (1970 / 174), Actor (movie) (1423 / 133), Model (1116 / 104), Reality star (606 / 46), Tv show host (479 / 42), Blogger (387 / 25), Writer (320 / 27), Journalist (296 / 22), Actor (soap) (283 / 23), Politician (270 / 29), Dancer (195 / 16), Family member (162 / 15), Pageant contestant (142 / 12), Fashion designer (130 / 14), Entrepreneur (131 / 12) | Actor (stage), Comedian, Soccer player | 428 / 40 / 24 | 5.88% | 9.41% | 9.24% |

The new snapshot’s frozen SigLIP2 classification baseline had not been evaluated at wrap-up.

## Track B numero-astrological phasor (2D regression)

Targets use the canonical `src.chrono_phasor.targets.compute_targets_for_births`. Verified configuration SHA-256: `ca946636efa2402ff3a37dc20c42cc7ca8388f8c0c9d70015f96bd3dce9c26a1`. Parameters: aligned Chaldean, A_astro 0.03, gamma 0.14976, phase swing 22°, dignity 0.5397, Venus radial epsilon 0.0545, Pluto mars_co_ruler, equal-area r6 0.344876, beta 0.9, radial span 0.4822, smoothstep order 5. Birth time is 09:00 local, numerology uses day of month, and 6 is the central disc.

Computed targets: 14,380/14,428 new-snapshot people and 25,175/25,175 old female-set people. 48 new people have no birth date and are masked. The v5 pool also has phasor targets. Unknown birthplaces use the canonical fallback (09:00 local solar time at longitude 0). Old female test targets exactly match the previously saved canonical targets.

The reusable joint kernel has a linear two-output head, trained with MSE on coordinates standardized on the training split, and includes this loss in Kendall uncertainty weighting. The learning-curve driver generates these targets for every batch.

The joint model's phasor test evaluation was not available at wrap-up. Completed frozen baselines on the old cleaned female test set:

| Model | Test n | 2D R² | 95% CI | p | Decoded balanced acc. | Decoded 95% CI | Decoded p |
|---|---|---|---|---|---|---|---|
| Birth-year spline ridge (class-balanced fit) | 1809 | +0.0296 | [+0.0154, +0.0428] | 0.0005 | 11.61% | [10.19, 13.09] | 0.2358 |
| buffalo_l ridge (class-balanced fit) | 1809 | +0.0096 | [+0.0002, +0.0180] | 0.0005 | 10.31% | [9.00, 11.71] | 0.8641 |
| SigLIP2 SO400M ridge (class-balanced fit) | 1809 | +0.0136 | [+0.0012, +0.0252] | 0.0005 | 11.81% | [10.40, 13.26] | 0.1808 |
| Combined SigLIP2 + ArcFace ridge (class-balanced fit) | 1809 | +0.0095 | [-0.0041, +0.0223] | 0.0005 | 11.90% | [10.62, 13.40] | 0.1528 |
| Shuffled training labels: buffalo_l ridge (mean of 5) | 1809 | -0.0058 | — | — | 11.02% | — | — |
| Shuffled training labels: SigLIP2 SO400M ridge (mean of 5) | 1809 | -0.0060 | — | — | 10.77% | — | — |
| Shuffled training labels: Combined SigLIP2 + ArcFace ridge (mean of 5) | 1809 | -0.0106 | — | — | 10.09% | — | — |

Ridge settings were selected on validation and refit on train+val. Face embeddings use PCA-256 fitted on training data. The decoder uses the existing Gaussian class scores, fitted on validation predictions, and equal quotas across classes 1–9. Decoded chance is 11.11%.

Earlier female-set results: frozen Round 3 ridge stack R² +0.023 [+0.014, +0.032]; birth year alone +0.025, on the full 2,385-person test set. On the cleaned 1,809-person subset used above, the earlier stack scored +0.0189. The rerun single-embedding frozen baselines are below the earlier stack; birth year remains the strongest predictor, and decoded accuracies are close to chance.

## Previous completed results: v4 joint model

Generated 2027-01-01 (Europe/Istanbul). Code: build_labels.py, build_bodies.py, frozen_eval.py, lookup_baselines.py, kernel_multihead/, write_results.py.

**The Western (tropical) Sun sign head has been removed** from the labels, the joint kernel and the frozen baselines. The sidereal Sun sign is retained, and sidereal (Lahiri) sign heads were added for the Moon, Mercury, Venus, Mars, Jupiter, Saturn, Uranus, Neptune, Pluto and Rahu (mean lunar node). Ketu is omitted because it is always in the sign opposite Rahu.

## Setup

- **Datasets:** new mixed-gender set, clean build **v4**: 11,792 people (5,896 M / 5,896 F), including 3,845 Turkish female people used only for training; 17,748 crops. Train 9,256 (4,628 M / 4,628 F), val 940, test 1,596. The test set is exactly the frozen test set clean/frozen_test_ids.csv (798 M / 798 F). 32 people have no birth date and are masked from date-derived heads. Old cleaned female set: 25,175 people, existing split train 21,528 / val 1,838 / test 1,809.
- **Birth instant:** 09:00 local civil time at the birthplace, using the birthplace IANA time zone from the offline gazetteer of research/chrono-phasor/data/chrono_data.py; UTC if unresolved. v4: 11727 resolved, 33 UTC fallback. Old set: 25123 resolved, 52 UTC fallback.
- **Astronomical seasons:** exact equinox/solstice instants (skyfield, JPL de421). Primary season label swaps spring↔autumn and summer↔winter for Southern-Hemisphere birthplaces (889 people in v4, 2505 in the old set). The no-flip result is secondary.
- **Sidereal signs:** floor(((λ − Lahiri ayanamsa) mod 360°)/30°), where λ is the geocentric apparent ecliptic longitude of date from skyfield. Jupiter through Pluto use system barycenters. All birth dates (1916–2022) lie within de421 (1899–2053). Lahiri ayanamsa = 23.85709° at J2000 plus IAU 2006 general precession. Rahu is the mean ascending lunar node referred to the mean equinox of date (Meeus, Astronomical Algorithms ch. 47), minus the same ayanamsa.
- **Other heads:** day number = 1 + ((day − 1) mod 9). Life Path reduces month, day and year digit sums separately, then their sum, to 1–9. Occupation classes are the top normalized professions with ≥100 people in train+val (max 20); other people are masked from that head. v4 has 14 occupation classes (8 in v3), so occupation scores are not directly comparable with the previous run.
- **Joint model:** one SigLIP2 ViT-B/16 backbone fine-tuned end to end with 16 heads and a single Kendall uncertainty-weighted loss; 8 epochs, best epoch selected by mean validation balanced accuracy over the non-gender heads (epoch 7). Each epoch uses one image per person and exactly 50/50 male/female images. Each class is balanced within every non-gender head by inverse-frequency cross-entropy weights recomputed each epoch. Weights are not stored in git.
- **Evaluation:** balanced accuracy; 95% CIs from stratified bootstrap (2,000); permutation p with fixed predictions (2,000 permutations, minimum ≈0.0005). For the joint model, BH q is across its 16 heads. For baselines, BH q is across predictors within each head and dataset, excluding the majority baseline. Frozen probes: class-balanced multinomial logistic regression on standardized embeddings reduced to 256 PCA components, C chosen on validation, refit on train+val.
- **Lookup baselines:** the majority class for each birth year, birth year+month, or full birth date in train+val, falling back to the global majority. These capture cyclic slow-planet signs better than the smooth birth-year logistic regression. Date-based baselines are calendar-derived and are reference points only; the full birth date nearly determines every astronomical label. For the gender head, the gender label itself is excluded.

## 1. Joint 16-head model (v4)

The best non-face baseline is the highest test balanced accuracy among majority, birth year, birth year + month, full birth date, first name and gender (including the lookup variants). The difference column is joint minus best non-face, in percentage points, with a paired bootstrap 95% CI where both predictions are available.

| Head | Balanced acc. | 95% CI | Chance | Best non-face baseline | p | q | Joint − best non-face (pp) |
|---|---:|---:|---:|---|---:|---:|---:|
| Gender (2) | 98.25% | [97.56, 98.87] | 50.00% | First name (top 500): 61.22% | 0.0005 | 0.0011 | — |
| Season, hemisphere-aware (4) | 23.64% | [21.61, 25.68] | 25.00% | Birth year + month + day: 84.30% | 0.8971 | 0.9569 | -60.66 [-63.55, -57.83] |
| Season, no flip (4, secondary) | 23.63% | [21.54, 25.69] | 25.00% | Birth year + month + day: 90.24% | 0.9020 | — | — |
| Day number (9) | 9.17% | [7.78, 10.57] | 11.11% | Birth year + month + day: 100.00% | 0.9940 | 0.9940 | -90.83 [-92.22, -89.41] |
| Sidereal Sun (12) | 9.28% | [7.92, 10.75] | 8.33% | Birth year + month + day: 60.59% | 0.1009 | 0.1615 | -51.31 [-54.19, -48.57] |
| Life Path (9) | 11.66% | [10.21, 13.27] | 11.11% | Full date lookup: 45.85% | 0.2429 | 0.2989 | -34.19 [-36.96, -31.53] |
| Occupation (14) | 44.31% | [39.28, 49.22] | 7.14% | Birth year + month + day: 18.45% | 0.0005 | 0.0011 | +25.86 [+19.80, +31.39] |
| Sidereal Moon (12) | 9.17% | [7.85, 10.64] | 8.33% | Full date lookup: 41.31% | 0.1144 | 0.1665 | -32.14 [-34.78, -29.51] |
| Sidereal Mercury (12) | 9.02% | [7.64, 10.37] | 8.33% | Birth year + month lookup: 70.74% | 0.1649 | 0.2199 | -61.72 [-64.23, -59.10] |
| Sidereal Venus (12) | 8.17% | [6.90, 9.49] | 8.33% | Birth year + month lookup: 75.26% | 0.5837 | 0.6671 | -67.08 [-69.63, -64.69] |
| Sidereal Mars (12) | 9.24% | [7.86, 10.58] | 8.33% | Birth year + month lookup: 82.32% | 0.0940 | 0.1615 | -73.08 [-75.38, -70.75] |
| Sidereal Jupiter (12) | 10.37% | [8.90, 11.84] | 8.33% | Birth year + month lookup: 94.97% | 0.0015 | 0.0030 | -84.60 [-86.44, -82.68] |
| Sidereal Saturn (12) | 16.20% | [14.43, 17.98] | 8.33% | Birth year + month lookup: 96.03% | 0.0005 | 0.0011 | -79.83 [-81.86, -77.74] |
| Sidereal Uranus (12) | 38.64% | [35.32, 41.78] | 8.33% | Birth year + month lookup: 93.76% | 0.0005 | 0.0011 | -55.12 [-58.60, -51.54] |
| Sidereal Neptune (12) | 61.66% | [57.08, 66.23] | 8.33% | Birth year: 96.15% | 0.0005 | 0.0011 | -34.49 [-39.19, -29.75] |
| Sidereal Pluto (12) | 55.59% | [52.69, 58.56] | 8.33% | Birth year: 95.27% | 0.0005 | 0.0011 | -39.68 [-42.52, -36.77] |
| Sidereal Rahu, mean node (12) | 10.91% | [9.44, 12.51] | 8.33% | Birth year + month lookup: 97.46% | 0.0005 | 0.0011 | -86.54 [-88.29, -84.85] |

Permutation p and BH q test each head against chance, not against the birth-year baseline. Neptune and Pluto have fewer populated signs, so a majority classifier can score above 1/12.

### Slow planets versus birth year, and Moon versus full date

Slow planets are judged against birth year alone. The birth-year score below is the better of the birth-year logistic regression and the birth-year lookup.

| Head | Joint | Reference baseline | Joint − reference (pp) | Verdict |
|---|---:|---|---:|---|
| Sidereal Jupiter (12) | 10.37% | Birth year lookup: 71.68% | -61.31 [-63.78, -58.81] | below reference |
| Sidereal Saturn (12) | 16.20% | Birth year lookup: 83.85% | -67.64 [-69.97, -65.11] | below reference |
| Sidereal Uranus (12) | 38.64% | Birth year lookup: 91.46% | -52.82 [-56.51, -48.95] | below reference |
| Sidereal Neptune (12) | 61.66% | Birth year: 96.15% | -34.49 [-39.19, -29.75] | below reference |
| Sidereal Pluto (12) | 55.59% | Birth year: 95.27% | -39.68 [-42.52, -36.77] | below reference |
| Sidereal Rahu, mean node (12) | 10.91% | Birth year lookup: 83.34% | -72.43 [-74.67, -70.10] | below reference |
| Sidereal Moon (12) | 9.17% | Full date lookup: 41.31% | -32.14 [-34.78, -29.51] | below reference |

### Joint model by gender

| Head | Male | Female | Accuracy | Macro-F1 |
|---|---:|---:|---:|---:|
| Gender (2) | 98.50% | 97.99% | 98.25% | 98.25% |
| Season, hemisphere-aware (4) | 23.38% | 23.61% | 23.56% | 23.24% |
| Day number (9) | 9.09% | 9.10% | 8.96% | 8.62% |
| Sidereal Sun (12) | 8.79% | 9.40% | 9.27% | 9.22% |
| Life Path (9) | 12.46% | 10.77% | 11.53% | 10.99% |
| Occupation (14) | 41.57% | 39.30% | 48.77% | 34.90% |
| Sidereal Moon (12) | 9.04% | 9.26% | 9.15% | 8.99% |
| Sidereal Mercury (12) | 8.51% | 9.93% | 8.77% | 8.52% |
| Sidereal Venus (12) | 8.31% | 7.77% | 8.15% | 7.97% |
| Sidereal Mars (12) | 9.71% | 8.93% | 8.96% | 8.47% |
| Sidereal Jupiter (12) | 9.83% | 10.74% | 10.21% | 9.64% |
| Sidereal Saturn (12) | 17.79% | 14.44% | 16.35% | 15.49% |
| Sidereal Uranus (12) | 39.81% | 37.79% | 44.55% | 38.12% |
| Sidereal Neptune (12) | 64.51% | 58.66% | 67.79% | 58.20% |
| Sidereal Pluto (12) | 58.10% | 60.40% | 65.41% | 54.04% |
| Sidereal Rahu, mean node (12) | 12.56% | 9.30% | 10.96% | 10.59% |

## 2. Label sanity checks

### Moon sensitivity to the assumed birth time

The Moon moves about 13° per day, so the assumed 09:00 label is noisy when the true birth time differs.

| Dataset | People with birth date | 00:00 differs from 09:00 | 23:59 differs from 09:00 | Either differs | Moon within 2° of a boundary |
|---|---:|---:|---:|---:|---:|
| v4 mixed-gender | 11760 | 16.14% | 27.05% | 43.19% | 12.54% |
| Old female | 25175 | 16.27% | 27.48% | 43.75% | 13.09% |

The two checks are asymmetric because 00:00 is 9 hours before 09:00 and 23:59 is 14 hours 59 minutes after it.

### How much birth year alone predicts

In-sample accuracy is the share of all labeled people whose sign equals the most common sign of their birth year (ordinary accuracy). Held-out columns are on the test split, with lookups fit on train+val only.

| Body | v4 majority accuracy | v4 year→sign accuracy | v4 test year lookup, balanced acc. | Old majority accuracy | Old year→sign accuracy | Old test year lookup, balanced acc. |
|---|---:|---:|---:|---:|---:|---:|
| Sidereal Sun (12) | 9.12% | 12.53% | 9.21% | 8.92% | 10.94% | 7.56% |
| Sidereal Moon (12) | 8.85% | 12.58% | 8.26% | 8.62% | 11.39% | 8.49% |
| Sidereal Mercury (12) | 9.29% | 20.47% | 18.00% | 9.10% | 19.32% | 16.91% |
| Sidereal Venus (12) | 9.68% | 23.21% | 20.17% | 9.94% | 23.16% | 21.97% |
| Sidereal Mars (12) | 10.14% | 29.71% | 25.74% | 10.19% | 28.80% | 26.92% |
| Sidereal Jupiter (12) | 9.27% | 72.30% | 71.68% | 9.39% | 72.62% | 72.03% |
| Sidereal Saturn (12) | 10.65% | 85.03% | 83.85% | 10.98% | 85.07% | 82.63% |
| Sidereal Uranus (12) | 23.84% | 94.15% | 91.46% | 24.33% | 94.23% | 91.71% |
| Sidereal Neptune (12) | 34.05% | 96.87% | 95.70% | 37.58% | 96.83% | 96.38% |
| Sidereal Pluto (12) | 36.82% | 96.37% | 82.37% | 37.33% | 96.21% | 94.90% |
| Sidereal Rahu, mean node (12) | 9.71% | 84.03% | 83.34% | 9.49% | 84.74% | 85.44% |

### Class distributions: v4 mixed-gender

| Body | Ari | Tau | Gem | Can | Leo | Vir | Lib | Sco | Sag | Cap | Aqu | Pis |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Sidereal Sun (12) | 1022 | 980 | 1015 | 992 | 1043 | 1072 | 924 | 931 | 953 | 919 | 973 | 936 |
| Sidereal Moon (12) | 1004 | 940 | 1002 | 960 | 989 | 977 | 978 | 968 | 945 | 1013 | 943 | 1041 |
| Sidereal Mercury (12) | 914 | 875 | 858 | 920 | 1060 | 1093 | 1048 | 1016 | 1068 | 998 | 982 | 928 |
| Sidereal Venus (12) | 873 | 1058 | 1020 | 958 | 1108 | 860 | 1138 | 832 | 884 | 1070 | 853 | 1106 |
| Sidereal Mars (12) | 882 | 956 | 1094 | 1135 | 1193 | 1127 | 1054 | 886 | 926 | 779 | 832 | 896 |
| Sidereal Jupiter (12) | 898 | 1067 | 1022 | 1090 | 1069 | 1038 | 1032 | 989 | 978 | 974 | 831 | 772 |
| Sidereal Saturn (12) | 1185 | 1252 | 1063 | 793 | 677 | 712 | 720 | 915 | 1024 | 1045 | 1199 | 1175 |
| Sidereal Uranus (12) | 199 | 295 | 338 | 421 | 522 | 711 | 904 | 1442 | 2110 | 2804 | 1722 | 292 |
| Sidereal Neptune (12) | 0 | 0 | 0 | 144 | 317 | 604 | 1022 | 1790 | 3704 | 4004 | 175 | 0 |
| Sidereal Pluto (12) | 0 | 0 | 303 | 789 | 1138 | 1650 | 2979 | 4330 | 568 | 3 | 0 | 0 |
| Sidereal Rahu, mean node (12) | 1016 | 1142 | 1136 | 1080 | 1035 | 1009 | 944 | 876 | 851 | 821 | 917 | 933 |

### Class distributions: Old female

| Body | Ari | Tau | Gem | Can | Leo | Vir | Lib | Sco | Sag | Cap | Aqu | Pis |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Sidereal Sun (12) | 2156 | 2141 | 2205 | 2216 | 2154 | 2246 | 2055 | 1983 | 1904 | 2008 | 2046 | 2061 |
| Sidereal Moon (12) | 2085 | 2016 | 2076 | 2115 | 2095 | 2043 | 2083 | 2094 | 2170 | 2112 | 2166 | 2120 |
| Sidereal Mercury (12) | 1932 | 1879 | 1921 | 2042 | 2223 | 2291 | 2260 | 2217 | 2140 | 2181 | 2135 | 1954 |
| Sidereal Venus (12) | 1826 | 2307 | 2123 | 2030 | 2495 | 1733 | 2502 | 1765 | 1871 | 2293 | 1755 | 2475 |
| Sidereal Mars (12) | 1853 | 2090 | 2274 | 2352 | 2566 | 2435 | 2310 | 2023 | 1982 | 1642 | 1804 | 1844 |
| Sidereal Jupiter (12) | 1872 | 2192 | 2259 | 2330 | 2363 | 2292 | 2241 | 2122 | 2081 | 2083 | 1773 | 1567 |
| Sidereal Saturn (12) | 2478 | 2515 | 1994 | 1449 | 1395 | 1509 | 1601 | 2129 | 2393 | 2463 | 2763 | 2486 |
| Sidereal Uranus (12) | 299 | 450 | 552 | 708 | 939 | 1407 | 1956 | 3619 | 5442 | 6124 | 3264 | 415 |
| Sidereal Neptune (12) | 0 | 0 | 0 | 230 | 463 | 950 | 1763 | 3808 | 9460 | 8251 | 250 | 0 |
| Sidereal Pluto (12) | 0 | 0 | 454 | 1233 | 1990 | 3521 | 7669 | 9397 | 910 | 1 | 0 | 0 |
| Sidereal Rahu, mean node (12) | 2149 | 2390 | 2375 | 2243 | 2220 | 2102 | 2003 | 2023 | 1893 | 1863 | 1974 | 1940 |

The recomputed sidereal Sun signs agree with the previous labels for 100.00% of v4 and 100.00% of the old set.

## 3. New mixed-gender set (v4): baselines

Balanced accuracy (%). † = BH q < 0.05 against chance.

| Head | ArcFace (buffalo_l) | SigLIP2 ViT-B/16 | Majority class | Birth year | Birth year lookup | Birth year + month | Birth year + month lookup | Birth year + month + day | Full date lookup | First name (top 500) | Gender label |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Gender (2) | 74.25† | 98.56† | 50.00 | 50.88 | — | 50.25 | — | 50.13 | — | 61.22† | — |
| Season, hemisphere-aware (4) | 26.26 | 25.21 | 25.00 | 26.63 | 25.64 | 83.28† | 81.48† | 84.30† | 47.11† | 24.08 | 24.17 |
| Season, no flip (4, secondary) | 26.58 | 24.87 | 25.00 | 27.16† | 26.37 | 88.90† | 87.28† | 90.24† | 52.75† | 24.08 | 24.98 |
| Day number (9) | 10.36 | 11.00 | 11.11 | 9.49 | 12.17 | 11.64 | 11.12 | 100.00† | 45.97† | 11.60 | 10.90 |
| Sidereal Sun (12) | 10.15† | 8.19 | 8.33 | 8.78 | 9.21 | 53.23† | 48.37† | 60.59† | 43.98† | 7.74 | 8.51 |
| Life Path (9) | 11.42 | 11.12 | 11.11 | 11.59 | 11.20 | 11.30 | 11.29 | 10.98 | 45.85† | 11.26 | 11.60 |
| Occupation (14) | 26.41† | 47.91† | 7.14 | 15.64† | 10.91† | 16.39† | 12.65† | 18.45† | 7.86 | 7.45 | 13.88† |
| Sidereal Moon (12) | 9.09 | 8.61 | 8.33 | 8.55 | 8.26 | 8.24 | 9.85 | 8.34 | 41.31† | 8.47 | 7.90 |
| Sidereal Mercury (12) | 9.59 | 7.94 | 8.33 | 10.10† | 18.00† | 50.81† | 70.74† | 51.25† | 43.40† | 8.18 | 8.17 |
| Sidereal Venus (12) | 7.77 | 7.61 | 8.33 | 8.91 | 20.17† | 25.16† | 75.26† | 25.76† | 43.79† | 8.18 | 8.32 |
| Sidereal Mars (12) | 7.29 | 8.32 | 8.33 | 9.72† | 25.74† | 14.25† | 82.32† | 14.37† | 43.89† | 7.87 | 7.69 |
| Sidereal Jupiter (12) | 8.60 | 10.00† | 8.33 | 11.02† | 71.68† | 10.02† | 94.97† | 9.76† | 43.71† | 7.76 | 8.64 |
| Sidereal Saturn (12) | 12.44† | 14.15† | 8.33 | 36.71† | 83.85† | 31.31† | 96.03† | 24.57† | 41.66† | 8.06 | 8.08 |
| Sidereal Uranus (12) | 25.27† | 35.42† | 8.33 | 89.50† | 91.46† | 89.24† | 93.76† | 83.36† | 28.40† | 8.67 | 9.64 |
| Sidereal Neptune (12) | 41.60† | 58.85† | 12.50 | 96.15† | 95.70† | 95.95† | 92.78† | 94.60† | 29.39† | 15.08† | 13.48 |
| Sidereal Pluto (12) | 40.68† | 53.01† | 12.50 | 95.27† | 82.37† | 84.36† | 82.58† | 83.74† | 28.21† | 17.30† | 19.16† |
| Sidereal Rahu, mean node (12) | 8.91 | 10.40† | 8.33 | 15.99† | 83.34† | 15.35† | 97.46† | 13.42† | 43.41† | 8.28 | 7.54 |

Frozen face probes, with CIs and significance:

| Head | Frozen probe | Balanced acc. | 95% CI | Chance | Best non-face baseline | p | q |
|---|---|---:|---:|---:|---|---:|---:|
| Gender (2) | ArcFace (buffalo_l) | 74.25% | [72.12, 76.38] | 50.00% | First name (top 500): 61.22% | 0.0005 | 0.0009 |
| Gender (2) | SigLIP2 ViT-B/16 | 98.56% | [97.93, 99.12] | 50.00% | First name (top 500): 61.22% | 0.0005 | 0.0009 |
| Season, hemisphere-aware (4) | ArcFace (buffalo_l) | 26.26% | [24.03, 28.34] | 25.00% | Birth year + month + day: 84.30% | 0.1104 | 0.1841 |
| Season, hemisphere-aware (4) | SigLIP2 ViT-B/16 | 25.21% | [23.18, 27.38] | 25.00% | Birth year + month + day: 84.30% | 0.4218 | 0.5272 |
| Season, no flip (4, secondary) | ArcFace (buffalo_l) | 26.58% | [24.48, 28.76] | 25.00% | Birth year + month + day: 90.24% | 0.0740 | 0.1233 |
| Season, no flip (4, secondary) | SigLIP2 ViT-B/16 | 24.87% | [22.66, 27.00] | 25.00% | Birth year + month + day: 90.24% | 0.5527 | 0.6141 |
| Day number (9) | ArcFace (buffalo_l) | 10.36% | [8.86, 11.94] | 11.11% | Birth year + month + day: 100.00% | 0.8256 | 0.9173 |
| Day number (9) | SigLIP2 ViT-B/16 | 11.00% | [9.52, 12.65] | 11.11% | Birth year + month + day: 100.00% | 0.5657 | 0.8052 |
| Sidereal Sun (12) | ArcFace (buffalo_l) | 10.15% | [8.68, 11.58] | 8.33% | Birth year + month + day: 60.59% | 0.0085 | 0.0170 |
| Sidereal Sun (12) | SigLIP2 ViT-B/16 | 8.19% | [6.85, 9.59] | 8.33% | Birth year + month + day: 60.59% | 0.5927 | 0.6586 |
| Life Path (9) | ArcFace (buffalo_l) | 11.42% | [9.77, 12.96] | 11.11% | Full date lookup: 45.85% | 0.3523 | 0.5585 |
| Life Path (9) | SigLIP2 ViT-B/16 | 11.12% | [9.64, 12.55] | 11.11% | Full date lookup: 45.85% | 0.5062 | 0.5625 |
| Occupation (14) | ArcFace (buffalo_l) | 26.41% | [21.89, 31.10] | 7.14% | Birth year + month + day: 18.45% | 0.0005 | 0.0006 |
| Occupation (14) | SigLIP2 ViT-B/16 | 47.91% | [42.95, 52.91] | 7.14% | Birth year + month + day: 18.45% | 0.0005 | 0.0006 |
| Sidereal Moon (12) | ArcFace (buffalo_l) | 9.09% | [7.76, 10.52] | 8.33% | Full date lookup: 41.31% | 0.1394 | 0.4648 |
| Sidereal Moon (12) | SigLIP2 ViT-B/16 | 8.61% | [7.28, 10.02] | 8.33% | Full date lookup: 41.31% | 0.3283 | 0.6091 |
| Sidereal Mercury (12) | ArcFace (buffalo_l) | 9.59% | [8.22, 11.15] | 8.33% | Birth year + month lookup: 70.74% | 0.0355 | 0.0507 |
| Sidereal Mercury (12) | SigLIP2 ViT-B/16 | 7.94% | [6.68, 9.32] | 8.33% | Birth year + month lookup: 70.74% | 0.6977 | 0.6977 |
| Sidereal Venus (12) | ArcFace (buffalo_l) | 7.77% | [6.49, 9.16] | 8.33% | Birth year + month lookup: 75.26% | 0.7986 | 0.8401 |
| Sidereal Venus (12) | SigLIP2 ViT-B/16 | 7.61% | [6.32, 8.99] | 8.33% | Birth year + month lookup: 75.26% | 0.8401 | 0.8401 |
| Sidereal Mars (12) | ArcFace (buffalo_l) | 7.29% | [5.96, 8.58] | 8.33% | Birth year + month lookup: 82.32% | 0.9275 | 0.9275 |
| Sidereal Mars (12) | SigLIP2 ViT-B/16 | 8.32% | [6.97, 9.65] | 8.33% | Birth year + month lookup: 82.32% | 0.5037 | 0.7196 |
| Sidereal Jupiter (12) | ArcFace (buffalo_l) | 8.60% | [7.26, 10.01] | 8.33% | Birth year + month lookup: 94.97% | 0.3458 | 0.3843 |
| Sidereal Jupiter (12) | SigLIP2 ViT-B/16 | 10.00% | [8.54, 11.56] | 8.33% | Birth year + month lookup: 94.97% | 0.0115 | 0.0192 |
| Sidereal Saturn (12) | ArcFace (buffalo_l) | 12.44% | [10.89, 14.07] | 8.33% | Birth year + month lookup: 96.03% | 0.0005 | 0.0006 |
| Sidereal Saturn (12) | SigLIP2 ViT-B/16 | 14.15% | [12.41, 15.84] | 8.33% | Birth year + month lookup: 96.03% | 0.0005 | 0.0006 |
| Sidereal Uranus (12) | ArcFace (buffalo_l) | 25.27% | [22.59, 28.30] | 8.33% | Birth year + month lookup: 93.76% | 0.0005 | 0.0006 |
| Sidereal Uranus (12) | SigLIP2 ViT-B/16 | 35.42% | [32.43, 38.60] | 8.33% | Birth year + month lookup: 93.76% | 0.0005 | 0.0006 |
| Sidereal Neptune (12) | ArcFace (buffalo_l) | 41.60% | [36.88, 46.27] | 8.33% | Birth year: 96.15% | 0.0005 | 0.0006 |
| Sidereal Neptune (12) | SigLIP2 ViT-B/16 | 58.85% | [54.56, 63.48] | 8.33% | Birth year: 96.15% | 0.0005 | 0.0006 |
| Sidereal Pluto (12) | ArcFace (buffalo_l) | 40.68% | [37.66, 43.60] | 8.33% | Birth year: 95.27% | 0.0005 | 0.0006 |
| Sidereal Pluto (12) | SigLIP2 ViT-B/16 | 53.01% | [50.06, 55.97] | 8.33% | Birth year: 95.27% | 0.0005 | 0.0006 |
| Sidereal Rahu, mean node (12) | ArcFace (buffalo_l) | 8.91% | [7.54, 10.35] | 8.33% | Birth year + month lookup: 97.46% | 0.2154 | 0.2692 |
| Sidereal Rahu, mean node (12) | SigLIP2 ViT-B/16 | 10.40% | [8.97, 11.88] | 8.33% | Birth year + month lookup: 97.46% | 0.0045 | 0.0064 |

## 4. Old cleaned female set: baselines

All people in this dataset are female, so there is no gender head and no gender baseline.

Balanced accuracy (%). † = BH q < 0.05 against chance.

| Head | AdaFace IR101 | buffalo_l | SigLIP2 SO400M | DINOv2-large | EVA02-large | ConvNeXt-V2-large | Majority class | Birth year | Birth year lookup | Birth year + month | Birth year + month lookup | Birth year + month + day | Full date lookup | First name (top 500) |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Season, hemisphere-aware (4) | 24.33 | 25.01 | 25.73 | 25.49 | 25.59 | 26.01 | 25.00 | 25.24 | 23.93 | 79.32† | 78.96† | 79.97† | 61.76† | 24.02 |
| Season, no flip (4, secondary) | 24.72 | 24.66 | 25.45 | 24.91 | 25.03 | 26.02 | 25.00 | 24.31 | 24.45 | 88.32† | 88.06† | 89.98† | 72.91† | 24.74 |
| Day number (9) | 12.22 | 10.75 | 12.28 | 12.62 | 13.12† | 12.02 | 11.11 | 10.85 | 11.98 | 12.08 | 13.25† | 100.00† | 69.40† | 10.34 |
| Sidereal Sun (12) | 8.91 | 8.62 | 7.97 | 8.99 | 8.77 | 9.22 | 8.33 | 8.37 | 7.56 | 56.02† | 54.70† | 63.72† | 66.64† | 7.32 |
| Life Path (9) | 11.17 | 12.53 | 11.30 | 11.32 | 11.03 | 10.36 | 11.11 | 10.78 | 11.91 | 11.46 | 12.89 | 11.26 | 69.67† | 11.66 |
| Occupation (20) | 19.43† | 20.74† | 39.51† | 31.59† | 33.33† | 28.13† | 5.00 | 13.86† | 8.00† | 11.69† | 7.82† | 10.64† | 6.40† | 8.97† |
| Sidereal Moon (12) | 9.26 | 9.42 | 8.32 | 9.17 | 8.72 | 9.38 | 8.33 | 8.97 | 8.49 | 8.12 | 9.66 | 8.08 | 62.22† | 8.25 |
| Sidereal Mercury (12) | 6.93 | 8.03 | 8.92 | 7.40 | 8.98 | 8.96 | 8.33 | 8.67 | 16.91† | 48.79† | 72.01† | 49.21† | 67.09† | 8.15 |
| Sidereal Venus (12) | 9.12 | 8.71 | 8.59 | 7.85 | 7.87 | 8.62 | 8.33 | 8.56 | 21.97† | 30.59† | 77.37† | 30.61† | 67.92† | 8.86 |
| Sidereal Mars (12) | 9.46 | 9.58 | 9.05 | 8.38 | 8.53 | 8.43 | 8.33 | 11.09† | 26.92† | 14.43† | 84.40† | 13.72† | 67.69† | 8.41 |
| Sidereal Jupiter (12) | 8.01 | 7.72 | 9.41 | 8.33 | 9.10 | 8.91 | 8.33 | 11.89† | 72.03† | 12.31† | 97.59† | 9.74† | 68.21† | 9.30 |
| Sidereal Saturn (12) | 15.33† | 15.28† | 19.27† | 14.98† | 14.79† | 14.63† | 8.33 | 41.11† | 82.63† | 38.22† | 97.27† | 37.11† | 65.21† | 9.62† |
| Sidereal Uranus (12) | 33.10† | 33.10† | 43.92† | 30.20† | 36.48† | 30.80† | 8.33 | 91.73† | 91.71† | 91.31† | 97.41† | 90.11† | 43.57† | 16.26† |
| Sidereal Neptune (12) | 55.42† | 55.31† | 65.38† | 54.96† | 56.58† | 52.05† | 12.50 | 96.98† | 96.38† | 96.49† | 94.16† | 96.47† | 36.79† | 26.14† |
| Sidereal Pluto (12) | 56.52† | 57.20† | 69.61† | 56.22† | 63.95† | 55.82† | 14.29 | 96.14† | 94.90† | 97.96† | 96.39† | 97.06† | 44.54† | 27.96† |
| Sidereal Rahu, mean node (12) | 9.44 | 9.88† | 11.85† | 9.77† | 10.61† | 10.44† | 8.33 | 17.19† | 85.44† | 16.35† | 98.39† | 15.04† | 68.17† | 8.54 |

Frozen face probes, with CIs and significance:

| Head | Frozen probe | Balanced acc. | 95% CI | Chance | Best non-face baseline | p | q |
|---|---|---:|---:|---:|---|---:|---:|
| Season, hemisphere-aware (4) | buffalo_l | 25.01% | [23.16, 27.03] | 25.00% | Birth year + month + day: 79.97% | 0.4923 | 0.6399 |
| Season, hemisphere-aware (4) | SigLIP2 SO400M | 25.73% | [23.75, 27.78] | 25.00% | Birth year + month + day: 79.97% | 0.2354 | 0.5100 |
| Season, no flip (4, secondary) | buffalo_l | 24.66% | [22.57, 26.71] | 25.00% | Birth year + month + day: 89.98% | 0.6407 | 0.7572 |
| Season, no flip (4, secondary) | SigLIP2 SO400M | 25.45% | [23.38, 27.44] | 25.00% | Birth year + month + day: 89.98% | 0.3288 | 0.7125 |
| Day number (9) | buffalo_l | 10.75% | [9.36, 12.15] | 11.11% | Birth year + month + day: 100.00% | 0.6717 | 0.7276 |
| Day number (9) | SigLIP2 SO400M | 12.28% | [10.85, 13.70] | 11.11% | Birth year + month + day: 100.00% | 0.0630 | 0.1299 |
| Sidereal Sun (12) | buffalo_l | 8.62% | [7.42, 9.87] | 8.33% | Full date lookup: 66.64% | 0.3383 | 0.4887 |
| Sidereal Sun (12) | SigLIP2 SO400M | 7.97% | [6.71, 9.23] | 8.33% | Full date lookup: 66.64% | 0.7176 | 0.8481 |
| Life Path (9) | buffalo_l | 12.53% | [10.96, 14.09] | 11.11% | Full date lookup: 69.67% | 0.0355 | 0.1538 |
| Life Path (9) | SigLIP2 SO400M | 11.30% | [9.84, 12.76] | 11.11% | Full date lookup: 69.67% | 0.3978 | 0.5977 |
| Occupation (20) | buffalo_l | 20.74% | [16.82, 24.85] | 5.00% | Birth year: 13.86% | 0.0005 | 0.0006 |
| Occupation (20) | SigLIP2 SO400M | 39.51% | [35.27, 43.63] | 5.00% | Birth year: 13.86% | 0.0005 | 0.0006 |
| Sidereal Moon (12) | buffalo_l | 9.42% | [8.18, 10.76] | 8.33% | Full date lookup: 62.22% | 0.0465 | 0.1754 |
| Sidereal Moon (12) | SigLIP2 SO400M | 8.32% | [7.05, 9.57] | 8.33% | Full date lookup: 62.22% | 0.5177 | 0.6207 |
| Sidereal Mercury (12) | buffalo_l | 8.03% | [6.82, 9.23] | 8.33% | Birth year + month lookup: 72.01% | 0.6867 | 0.8115 |
| Sidereal Mercury (12) | SigLIP2 SO400M | 8.92% | [7.64, 10.27] | 8.33% | Birth year + month lookup: 72.01% | 0.1864 | 0.3029 |
| Sidereal Venus (12) | buffalo_l | 8.71% | [7.44, 9.98] | 8.33% | Birth year + month lookup: 77.37% | 0.2854 | 0.4199 |
| Sidereal Venus (12) | SigLIP2 SO400M | 8.59% | [7.23, 9.91] | 8.33% | Birth year + month lookup: 77.37% | 0.3553 | 0.4199 |
| Sidereal Mars (12) | buffalo_l | 9.58% | [8.17, 10.96] | 8.33% | Birth year + month lookup: 84.40% | 0.0325 | 0.0603 |
| Sidereal Mars (12) | SigLIP2 SO400M | 9.05% | [7.71, 10.43] | 8.33% | Birth year + month lookup: 84.40% | 0.1439 | 0.2079 |
| Sidereal Jupiter (12) | buffalo_l | 7.72% | [6.46, 9.01] | 8.33% | Birth year + month lookup: 97.59% | 0.8051 | 0.8051 |
| Sidereal Jupiter (12) | SigLIP2 SO400M | 9.41% | [8.10, 10.81] | 8.33% | Birth year + month lookup: 97.59% | 0.0600 | 0.1114 |
| Sidereal Saturn (12) | buffalo_l | 15.28% | [13.58, 16.94] | 8.33% | Birth year + month lookup: 97.27% | 0.0005 | 0.0005 |
| Sidereal Saturn (12) | SigLIP2 SO400M | 19.27% | [17.50, 21.23] | 8.33% | Birth year + month lookup: 97.27% | 0.0005 | 0.0005 |
| Sidereal Uranus (12) | buffalo_l | 33.10% | [29.75, 36.58] | 8.33% | Birth year + month lookup: 97.41% | 0.0005 | 0.0005 |
| Sidereal Uranus (12) | SigLIP2 SO400M | 43.92% | [40.52, 47.30] | 8.33% | Birth year + month lookup: 97.41% | 0.0005 | 0.0005 |
| Sidereal Neptune (12) | buffalo_l | 55.31% | [50.01, 60.02] | 8.33% | Birth year: 96.98% | 0.0005 | 0.0005 |
| Sidereal Neptune (12) | SigLIP2 SO400M | 65.38% | [60.89, 69.52] | 8.33% | Birth year: 96.98% | 0.0005 | 0.0005 |
| Sidereal Pluto (12) | buffalo_l | 57.20% | [53.71, 60.96] | 8.33% | Birth year + month: 97.96% | 0.0005 | 0.0005 |
| Sidereal Pluto (12) | SigLIP2 SO400M | 69.61% | [66.24, 72.83] | 8.33% | Birth year + month: 97.96% | 0.0005 | 0.0005 |
| Sidereal Rahu, mean node (12) | buffalo_l | 9.88% | [8.54, 11.31] | 8.33% | Birth year + month lookup: 98.39% | 0.0100 | 0.0130 |
| Sidereal Rahu, mean node (12) | SigLIP2 SO400M | 11.85% | [10.46, 13.38] | 8.33% | Birth year + month lookup: 98.39% | 0.0005 | 0.0008 |

## 5. Occupation confusion summary (joint model)

Occupation balanced accuracy 44.31%, macro-F1 34.90%, test n = 1386.

| True occupation | n | Recall | Most common wrong prediction |
|---|---:|---:|---|
| Social Media Star | 530 | 68.68% | Reality star (42) |
| Actor (TV) | 287 | 28.92% | Model (44) |
| Singer/Rapper | 187 | 33.16% | Social Media Star (30) |
| Actor (movie) | 155 | 25.81% | Actor (TV) (36) |
| Soccer player | 58 | 84.48% | Singer/Rapper (3) |
| Model | 35 | 54.29% | Social Media Star (8) |
| Reality star | 36 | 41.67% | Tv show host (6) |
| Tv show host | 16 | 6.25% | Comedian (4) |
| Football player | 17 | 58.82% | Basketball player (3) |
| Politician | 15 | 60.00% | Writer (2) |
| Basketball player | 22 | 72.73% | Singer/Rapper (2) |
| Comedian | 10 | 30.00% | Actor (TV) (2) |
| Writer | 9 | 33.33% | Politician (3) |
| Actor (soap) | 9 | 22.22% | Tv show host (2) |

## Takeaways

- Gender reaches 98.25% (best non-face: First name (top 500): 61.22%). Occupation reaches 44.31% across 14 classes (best non-face: Birth year + month + day: 18.45%).
- Fast-changing date-derived heads (hemisphere-aware season, day number, Sun, Life Path, Moon, Mercury, Venus, Mars): none is significantly above chance in the joint model after BH correction.
- The joint model is above chance on several slow planets, consistent with age and era cues in the photos. For 6 of 6 slow bodies (Jupiter, Saturn, Uranus, Neptune, Pluto, Rahu), it scores below birth year alone. Beating chance on these heads is therefore not evidence of an astronomical signal beyond age.
