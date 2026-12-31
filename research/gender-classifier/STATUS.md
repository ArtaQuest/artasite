# FamousBirthdays Binary Gender Classifier — Status

Updated: 2027-01-01T00:46:14+03:00

- PR: https://github.com/ArtaQuest/artasite/pull/659 (branch gender-classifier)
- v2 complete: SigLIP2 + ConvNeXt-V2 kernels COMPLETE; frozen val probes COMPLETE.
- v2 best: frozen SigLIP2 LogReg 99.54% [99.09, 99.89], AUC 0.9978 [0.9935, 1.0000]; ensembles do not beat it on v2.
- Restarted InsightFace watcher (it had stopped) to process newly downloaded photos for a possible v3.
- Photo downloader still running (PID 452873).
