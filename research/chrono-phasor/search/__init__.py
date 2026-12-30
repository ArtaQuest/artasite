"""CP-3 Parameter search on frozen embeddings under CP-0 alignment guardrails."""

from .param_space import (
    DEFAULT_SEARCH_BOUNDS,
    candidate_from_dict,
    candidate_to_dict,
    is_admissible,
    sample_candidates,
)
from .probes import (
    FastRidge2D,
    evaluate_predictions,
    fit_and_eval_mlp,
    fit_and_eval_ridge,
    permutation_test_ridge,
    resample_uniform,
)
from .search import (
    load_train_val_embeddings,
    run_parameter_search,
)

__all__ = [
    "DEFAULT_SEARCH_BOUNDS",
    "FastRidge2D",
    "candidate_from_dict",
    "candidate_to_dict",
    "evaluate_predictions",
    "fit_and_eval_mlp",
    "fit_and_eval_ridge",
    "is_admissible",
    "load_train_val_embeddings",
    "permutation_test_ridge",
    "resample_uniform",
    "run_parameter_search",
    "sample_candidates",
]
