# Copyright 2026 Fliega (http://fliega.com). GNU GPL v3 or later.
#
# Calibration with more than one dimension, for questions the built-in worker does not answer.
#
#   Rscript bridge_mirt.R scored_matrix.csv 2 parameters.json
#
# The first argument is the matrix from the export, the second one the number of dimensions, the third one the output.
# Needs the packages mirt and jsonlite.

arguments <- commandArgs(TRUE)
if (length(arguments) != 3 || is.na(suppressWarnings(as.integer(arguments[2])))) {
  stop("Usage: Rscript bridge_mirt.R <scored_matrix.csv> <dimensions> <output.json>")
}
suppressPackageStartupMessages(library(mirt))
dimensions <- as.integer(arguments[2])

scores <- read.csv(arguments[1], na.strings = "NA", check.names = FALSE)[, -1, drop = FALSE]
scores <- scores[, vapply(scores, function(x) length(unique(na.omit(x))) > 1, logical(1)), drop = FALSE]
categories <- as.data.frame(lapply(scores, function(x) {
  if (length(unique(na.omit(x))) > 9) x <- round(x * 8)
  as.integer(factor(x)) - 1L
}), check.names = FALSE)
categories <- categories[rowSums(!is.na(categories)) > 0, , drop = FALSE]
types <- ifelse(vapply(categories, max, numeric(1), na.rm = TRUE) == 1, "2PL", "graded")

# From three dimensions on, a grid of points gets too large, so the integral is simulated.
method <- if (dimensions > 2) "QMCEM" else "EM"
model <- mirt(categories, dimensions, itemtype = types, method = method, verbose = FALSE, technical = list(NCYCLES = 2000))
loadings <- summary(model, rotate = if (dimensions > 1) "oblimin" else "none", verbose = FALSE)

result <- list(
  dimensions = dimensions,
  students = nrow(categories),
  converged = extract.mirt(model, "converged"),
  AIC = extract.mirt(model, "AIC"),
  BIC = extract.mirt(model, "BIC"),
  logLik = extract.mirt(model, "logLik"),
  items = colnames(categories),
  parameters = as.data.frame(coef(model, simplify = TRUE)$items),
  loadings = as.data.frame(unclass(loadings$rotF)),
  correlations = as.data.frame(loadings$fcor)
)
writeLines(jsonlite::toJSON(result, auto_unbox = TRUE, digits = 5, na = "null", dataframe = "rows", pretty = TRUE), arguments[3])
