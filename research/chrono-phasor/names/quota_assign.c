/* Exact maximum-score assignment with fixed class capacities.
   Successive shortest paths on the residual graph of 9 classes. */
#include <stdlib.h>
#include <math.h>
#include <stdint.h>

void quota_c(const double *S, int n, int K, const int *q, const double *bias, int *d) {
    double *A = malloc(sizeof(double) * n * K);
    int *cnt = calloc(K, sizeof(int));
    double *cost = malloc(sizeof(double) * K * K);
    int *who = malloc(sizeof(int) * K * K);
    double *dist = malloc(sizeof(double) * K);
    int *prev = malloc(sizeof(int) * K);
    int *path_node = malloc(sizeof(int) * (K + 1));
    int *path_item = malloc(sizeof(int) * (K + 1));

    for (int i = 0; i < n; ++i) {
        int best = 0;
        for (int k = 0; k < K; ++k) {
            A[i*K+k] = S[i*K+k] + bias[k];
            if (A[i*K+k] > A[i*K+best]) best = k;
        }
        d[i] = best;
        cnt[best]++;
    }

    while (1) {
        int excess = 0;
        for (int k = 0; k < K; ++k) if (cnt[k] > q[k]) excess += cnt[k] - q[k];
        if (!excess) break;

        for (int e = 0; e < K*K; ++e) { cost[e] = INFINITY; who[e] = -1; }
        for (int i = 0; i < n; ++i) {
            int a = d[i];
            for (int b = 0; b < K; ++b) if (b != a) {
                double c = A[i*K+a] - A[i*K+b];
                if (c < cost[a*K+b]) { cost[a*K+b] = c; who[a*K+b] = i; }
            }
        }
        for (int k = 0; k < K; ++k) {
            dist[k] = cnt[k] > q[k] ? 0.0 : INFINITY;
            prev[k] = -1;
        }
        for (int it = 0; it < K-1; ++it) {
            int changed = 0;
            for (int a = 0; a < K; ++a) if (isfinite(dist[a])) {
                for (int b = 0; b < K; ++b) if (who[a*K+b] >= 0) {
                    double nd = dist[a] + cost[a*K+b];
                    if (!isfinite(dist[b]) || nd < dist[b] - 1e-12 * (1.0 + fabs(dist[b]))) {
                        dist[b] = nd; prev[b] = a; changed = 1;
                    }
                }
            }
            if (!changed) break;
        }
        int target = -1;
        for (int k = 0; k < K; ++k)
            if (cnt[k] < q[k] && isfinite(dist[k]) && (target < 0 || dist[k] < dist[target]))
                target = k;
        if (target < 0) {
            for (int i=0;i<n;++i) d[i] = -1;
            break;
        }
        int len = 0, cur = target;
        while (prev[cur] >= 0 && len < K) {
            int a = prev[cur];
            path_node[len] = cur;
            path_item[len] = who[a*K+cur];
            ++len;
            cur = a;
        }
        int source = cur;
        for (int j = len-1; j >= 0; --j) d[path_item[j]] = path_node[j];
        cnt[source]--;
        cnt[target]++;
    }
    free(A); free(cnt); free(cost); free(who); free(dist); free(prev); free(path_node); free(path_item);
}
