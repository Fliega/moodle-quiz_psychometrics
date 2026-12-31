# Copyright 2026 Fliega (http://fliega.com). GNU GPL v3 or later.
#
# Reliability, item parameters and curves of a Moodle quiz with the packages psych and mirt.
#
# Start it in the folder that holds scored_matrix.csv:
#   Rscript run_psychometrics.R
# The results are written to the folder "results" beside this file.

options(repos = c(CRAN = "https://cloud.r-project.org"))
# The curves need latticeExtra, which mirt does not install itself.
for (name in c("psych", "mirt", "latticeExtra")) {
  if (!requireNamespace(name, quietly = TRUE)) install.packages(name)
}
suppressPackageStartupMessages({
  library(psych)
  library(mirt)
})

# Rscript knows the path of this file and writes blanks in it as ~+~. In RStudio, set the working directory first.
file_argument <- grep("^--file=", commandArgs(FALSE), value = TRUE)
if (length(file_argument) == 1) {
  setwd(dirname(gsub("~+~", " ", sub("^--file=", "", file_argument), fixed = TRUE)))
}
dir.create("results", showWarnings = FALSE)

data <- read.csv("scored_matrix.csv", na.strings = "NA", colClasses = c(id = "character"), check.names = FALSE)
scores <- data[, -1, drop = FALSE]

# Questions without differences cannot be used by any model.
varied <- vapply(scores, function(x) length(unique(na.omit(x))) > 1, logical(1))
if (any(!varied)) message("Left out, all students got the same marks: ", paste(names(scores)[!varied], collapse = ", "))
scores <- scores[, varied, drop = FALSE]
if (ncol(scores) < 3) stop("At least three questions with different results are needed.")

# Classical statistics. Pairs of questions that no student got together have no correlation.
reliability <- psych::alpha(scores, check.keys = FALSE, warnings = FALSE)
print(reliability$total)
write.csv(cbind(item = rownames(reliability$item.stats), reliability$item.stats), "results/classical.csv", row.names = FALSE)
omega_result <- tryCatch(
  suppressWarnings(psych::omega(scores, nfactors = 1, plot = FALSE)),
  error = function(e) NULL
)
if (!is.null(omega_result)) cat("Omega total:", round(omega_result$omega.tot, 3), "\n")

# Marks become ordered categories 0, 1, 2, ... More than nine different marks are grouped.
categories <- as.data.frame(lapply(scores, function(x) {
  if (length(unique(na.omit(x))) > 9) x <- round(x * 8)
  as.integer(factor(x)) - 1L
}), check.names = FALSE)
steps <- vapply(categories, function(x) max(x, na.rm = TRUE), numeric(1))
types <- ifelse(steps == 1, "2PL", "graded")

if (nrow(categories) < 100) {
  message("Fewer than 100 students: item parameters would not be reliable, so no model is calculated.")
} else {
  answered <- rowSums(!is.na(categories)) > 0
  model <- mirt(categories[answered, , drop = FALSE], 1, itemtype = types, verbose = FALSE, technical = list(NCYCLES = 2000))
  print(model)
  parameters <- coef(model, IRTpars = TRUE, simplify = TRUE)$items
  write.csv(cbind(item = rownames(parameters), parameters), "results/item_parameters.csv", row.names = FALSE)
  ability <- fscores(model, full.scores.SE = TRUE)
  write.csv(data.frame(id = data$id[answered], ability), "results/abilities.csv", row.names = FALSE)

  pdf("results/curves.pdf", width = 10, height = 7)
  print(plot(model, type = "infoSE", main = "Test information and standard error"))
  print(plot(model, type = "score", main = "Expected score"))
  for (start in seq(1, ncol(categories), by = 9)) {
    items <- start:min(start + 8, ncol(categories))
    print(plot(model, type = "trace", which.items = items, main = "Item characteristic curves"))
  }
  invisible(dev.off())
}
cat("Finished. See the folder results.\n")
