/**
 * @file
 * Shared Dropzone upload primitives for the media ecosystem.
 *
 * Factorised out of media_drop's deposit upload (media-drop-upload.js) so
 * the Media Drop deposit page and the light-table album upload share one
 * implementation for:
 * - recursive folder drag & drop (webkit entries) and relative paths,
 * - Dropzone creation with the common chunking defaults,
 * - per-file status marking in previews.
 *
 * Consumers keep their own accept/sending/success/queuecomplete logic
 * (depot-specific fields vs album attributes); this module only owns the
 * mechanics. Exposes Drupal.MediaUploadDropzone.
 */

(function (Drupal, $) {
  "use strict";

  // Duplicate pre-checks are full Drupal requests, one per added file.
  // A recursive folder drop can add hundreds of files at once: firing
  // them all in parallel exhausts the PHP worker pool and the hosting
  // answers 508 "Resource Limit Is Reached" (CloudLinux entry
  // processes), which then also blocks the real uploads. Keep only a
  // couple of checks in flight and back off briefly after a 508.
  var duplicateCheckQueue = [];
  var duplicateChecksInFlight = 0;
  var duplicateCheckCooldownUntil = 0;
  var duplicateCheckTimer = null;
  var DUPLICATE_CHECK_CONCURRENCY = 2;
  var DUPLICATE_CHECK_COOLDOWN_MS = 3000;

  function drainDuplicateCheckQueue() {
    if (!duplicateCheckQueue.length || duplicateChecksInFlight >= DUPLICATE_CHECK_CONCURRENCY) {
      return;
    }
    var wait = duplicateCheckCooldownUntil - Date.now();
    if (wait > 0) {
      if (!duplicateCheckTimer) {
        duplicateCheckTimer = window.setTimeout(function () {
          duplicateCheckTimer = null;
          drainDuplicateCheckQueue();
        }, wait);
      }
      return;
    }
    var job = duplicateCheckQueue.shift();
    duplicateChecksInFlight++;
    var resourceLimited = false;
    job
      .request()
      .done(function (response) {
        job.result(response);
      })
      .fail(function (xhr) {
        resourceLimited = !!(xhr && xhr.status === 508);
        // Fail open: the server re-checks duplicates before storing.
        job.result(null);
      })
      .always(function () {
        duplicateChecksInFlight--;
        if (resourceLimited) {
          duplicateCheckCooldownUntil = Date.now() + DUPLICATE_CHECK_COOLDOWN_MS;
        }
        drainDuplicateCheckQueue();
      });
  }

  function scheduleDuplicateCheck(request, result) {
    duplicateCheckQueue.push({ request: request, result: result });
    drainDuplicateCheckQueue();
  }

  var MediaUploadDropzone = {
    /**
     * Returns the relative folder path of a file, if any.
     *
     * Checks the shared property first, then the legacy media_drop one
     * (kept for compatibility with media-drop-upload.js), then the
     * browser-provided webkitRelativePath.
     */
    getRelativePath: function (file) {
      var path =
        file._mediaUploadRelativePath ||
        file._mediaDropRelativePath ||
        file._ltUploadRelativePath ||
        file.webkitRelativePath ||
        "";
      return String(path).replace(/\\/g, "/").replace(/^\/+/, "");
    },

    /**
     * Records the browser relative path on a file picked from an <input>.
     */
    markRelativePath: function (file) {
      if (!file._mediaUploadRelativePath) {
        file._mediaUploadRelativePath = file.webkitRelativePath || file.name;
      }
      return file;
    },

    /**
     * Recursively collects files from dropped directory entries.
     *
     * Each collected file gets _mediaUploadRelativePath set to its path
     * relative to the dropped root(s).
     */
    collectFolderEntries: function (entries) {
      var files = [];

      function readAllEntries(reader) {
        return new Promise(function (resolve) {
          var all = [];
          (function readNext() {
            reader.readEntries(
              function (batch) {
                if (!batch.length) {
                  resolve(all);
                  return;
                }
                all.push.apply(all, batch);
                readNext();
              },
              function () {
                resolve(all);
              }
            );
          })();
        });
      }

      function traverse(entry, path) {
        if (entry.isFile) {
          return new Promise(function (resolve) {
            entry.file(
              function (file) {
                var relative = path + file.name;
                file._mediaUploadRelativePath = relative;
                // Legacy property: media-drop-upload.js reads it.
                file._mediaDropRelativePath = relative;
                files.push(file);
                resolve();
              },
              function () {
                resolve();
              }
            );
          });
        }
        if (entry.isDirectory) {
          return readAllEntries(entry.createReader()).then(function (children) {
            return children.reduce(function (promise, child) {
              return promise.then(function () {
                return traverse(child, path + entry.name + "/");
              });
            }, Promise.resolve());
          });
        }
        return Promise.resolve();
      }

      return entries
        .reduce(function (promise, entry) {
          return promise.then(function () {
            return traverse(entry, "");
          });
        }, Promise.resolve())
        .then(function () {
          return files;
        });
    },

    /**
     * Binds recursive folder drops on a Dropzone element.
     *
     * Plain file drops are left to Dropzone's default handler; when a
     * directory is present the drop is intercepted (capture phase) and
     * the collected files are handed to onCollected(files, dropzone).
     *
     * @param {HTMLElement} element
     *   The Dropzone element.
     * @param {object} dropzone
     *   The Dropzone instance.
     * @param {Function} onCollected
     *   Called with the collected files after a folder drop.
     */
    bindFolderDrop: function (element, dropzone, onCollected) {
      var self = this;
      if (!element) {
        return;
      }
      element.addEventListener(
        "drop",
        function (event) {
          var dataTransfer = event.dataTransfer;
          if (!dataTransfer || !dataTransfer.items || !dataTransfer.items.length) {
            return;
          }
          var entries = [];
          for (var i = 0; i < dataTransfer.items.length; i++) {
            var item = dataTransfer.items[i];
            if (item.kind !== "file") {
              return;
            }
            var entry = item.webkitGetAsEntry ? item.webkitGetAsEntry() : null;
            if (!entry) {
              return;
            }
            entries.push(entry);
          }
          // No directory: let Dropzone handle the drop.
          if (!entries.some(function (e) { return e.isDirectory; })) {
            return;
          }
          event.preventDefault();
          event.stopImmediatePropagation();
          $(element).removeClass("dz-drag-hover");

          self.collectFolderEntries(entries).then(function (files) {
            files.forEach(function (file) {
              dropzone.addFile(file);
            });
            if (typeof onCollected === "function") {
              onCollected(files, dropzone);
            }
          });
        },
        true
      );
    },


    /**
     * Creates a Dropzone with the full Media Drop deposit behaviour:
     * elaborate animated previews (success/error/warning marks, status
     * text, progress bar), abort/retry buttons, chunk-metadata restore
     * on retry, folder drops and the "clear completed" button.
     *
     * This is the exact code that used to live in media_drop's
     * media-drop-upload.js (initDropzone/setFileStatus/retryUpload/
     * showClearSuccessButton), parameterised by callbacks for the parts
     * that are specific to each consumer:
     * - options.validateFile(file): return an error string to reject the
     *   file in accept() before anything is sent (depot: user name).
     * - options.duplicateData(file): payload for the name+size duplicate
     *   pre-check POST (options.duplicateCheckUrl); skipped when unset.
     * - options.onSending(file, xhr, formData, helpers): append consumer
     *   fields; return false to abort (the uploading status is set by
     *   the factory after this callback).
     * - options.onSuccess(file, response) / options.onError(...): extra
     *   consumer reactions (shared status handling always runs first).
     * - options.onQueueComplete(dropzone): consumer end-of-batch work
     *   (depot: refresh list + notify; light table: reload page).
     * - options.onFolderCollected(files): after a folder drop.
     * - options.$rootContainer + options.dropzoneContainerSelector +
     *   options.showClearButton: "clear completed uploads" button.
     * - options.announceSuccess (default true).
     * - options.successText: status text on success (default "Transferred").
     * - options.processingText: status text shown at 100% sent, while
     *   the server finishes processing (unset = keep "Uploading...").
     * - options.progressUrl: URL template containing __TOKEN__ for the
     *   server-side phase readout (UploadProgressService). When set, a
     *   per-file token is generated, sent with every chunk
     *   (upload_progress_token) and polled while the file is in flight;
     *   the returned phase text replaces the status text. Server phases
     *   always win over processingText. Unset = no polling (legacy).
     *
     * Helpers exposed to callbacks: fileData(file) (per-file metadata
     * store used across retries) and getRelativePath(file).
     */
    createFullDropzone: function (element, options) {
      options = options || {};
      var fileDataStore = {};

      var helpers = {
        fileData: function (file) {
          if (!fileDataStore[file.name]) {
            fileDataStore[file.name] = {};
          }
          var entry = fileDataStore[file.name];
          if (!entry.file) {
            entry.file = file;
          }
          if (!entry.originalName) {
            entry.originalName = file._mediaDropOriginalName || file.name;
          }
          if (!entry.mimeType) {
            entry.mimeType = file._mediaDropMimeType || file.type;
          }
          if (!entry.relativePath) {
            entry.relativePath = MediaUploadDropzone.getRelativePath(file);
          }
          return entry;
        },

        getRelativePath: function (file) {
          return MediaUploadDropzone.getRelativePath(file);
        },

    setFileStatus: function (file, status, message, isDuplicate, dropzone) {
      const self = this;
      const $preview = $(file.previewElement);

      // Remove old status classes
      $preview.removeClass("dz-uploading dz-success dz-error dz-duplicate");

      // Helper to show SVG mark and force it to stay visible
      const forceShowMark = function ($mark) {
        const styleStr =
          "display: block !important; position: absolute !important; top: 2px !important; right: 2px !important; width: 24px !important; height: 24px !important; z-index: 20 !important;";
        $mark.attr("style", styleStr);
        $mark[0].style.cssText = styleStr;

        // Keep reapplying the style if Dropzone removes it
        let counter = 0;
        const interval = setInterval(() => {
          if (counter > 20 || !$mark.closest("body").length) {
            clearInterval(interval);
            return;
          }
          const currentDisplay = $mark.css("display");
          if (currentDisplay !== "block") {
            $mark.attr("style", styleStr);
            $mark[0].style.cssText = styleStr;
          }
          counter++;
        }, 50);
      };

      // Helper to hide mark
      const hideMark = function ($mark) {
        $mark.attr("style", "display: none !important;");
        $mark[0].style.cssText = "display: none !important;";
      };

      if (status === "success") {
        file.uploadStatus = "success";
        $preview.addClass("dz-success");
        $preview.find(".dz-status-icon").html("✓");
        $preview.find(".dz-status-text").text(options.successText || Drupal.t("Transferred"));
        forceShowMark($preview.find(".dz-success-mark"));
        hideMark($preview.find(".dz-error-mark"));
        hideMark($preview.find(".dz-warning-mark"));
        $preview.find(".dz-retry-button").addClass("dz-hidden");
        $preview.find(".dz-abort-button").addClass("dz-hidden");
        $preview.find(".dz-remove").removeClass("dz-hidden");
        $preview.find(".dz-error-message").hide();
      } else if (status === "error" && isDuplicate) {
        file.uploadStatus = "error";
        // Duplicate file: show warning, no retry
        $preview.addClass("dz-duplicate");
        $preview.find(".dz-status-icon").html("⚠");
        $preview
          .find(".dz-status-text")
          .text(message || Drupal.t("File exists"));
        $preview.find(".dz-error-message span").text(message || "");
        hideMark($preview.find(".dz-success-mark"));
        hideMark($preview.find(".dz-error-mark"));
        forceShowMark($preview.find(".dz-warning-mark"));
        $preview.find(".dz-error-message").show();
        $preview.find(".dz-retry-button").addClass("dz-hidden");
        $preview.find(".dz-abort-button").addClass("dz-hidden");
        $preview.find(".dz-remove").removeClass("dz-hidden");
      } else if (status === "error") {
        file.uploadStatus = "error";
        // Other error: show error, allow retry
        $preview.addClass("dz-error");
        $preview.find(".dz-status-icon").html("✕");
        $preview.find(".dz-status-text").text(message || Drupal.t("Error"));
        $preview.find(".dz-error-message span").text(message || "");
        hideMark($preview.find(".dz-success-mark"));
        forceShowMark($preview.find(".dz-error-mark"));
        hideMark($preview.find(".dz-warning-mark"));
        $preview.find(".dz-error-message").show();
        $preview.find(".dz-abort-button").addClass("dz-hidden");
        $preview.find(".dz-remove").removeClass("dz-hidden");

        // Show retry button on error
        const $retryBtn = $preview
          .find(".dz-retry-button")
          .removeClass("dz-hidden");

        // Attach retry handler
        $retryBtn.off("click").on("click", function (e) {
          e.preventDefault();
          e.stopPropagation();
          if (dropzone) {
            self.retryUpload(file, dropzone);
          } else {
            console.error("Dropzone instance not found");
          }
        });
      } else if (status === "uploading") {
        file.uploadStatus = "uploading";
        $preview.addClass("dz-uploading");
        $preview.find(".dz-status-text").text(Drupal.t("Uploading..."));
        hideMark($preview.find(".dz-success-mark"));
        hideMark($preview.find(".dz-error-mark"));
        hideMark($preview.find(".dz-warning-mark"));
        $preview.find(".dz-retry-button").addClass("dz-hidden");
        $preview.find(".dz-abort-button").removeClass("dz-hidden");
        $preview.find(".dz-remove").addClass("dz-hidden");
        $preview.find(".dz-error-message").hide();
        // Force progress bar to show - remove inline style that might override CSS
        const $progress = $preview.find(".dz-progress");
        $progress.removeAttr("style");
        $progress.css("display", "block");

        // Show abort button
        const $abortBtn = $preview.find(".dz-abort-button");
        $abortBtn.off("click").on("click", function (e) {
          e.preventDefault();
          e.stopPropagation();
          console.log("🛑 Abort clicked for:", file.name);
          if (dropzone) {
            console.log("🔴 Cancelling upload and removing file...");
            // Remove the file - this actually stops the XHR request in Dropzone
            dropzone.removeFile(file);
            if (typeof Drupal.announce === "function") {
              Drupal.announce(Drupal.t("Upload cancelled"), "polite");
            }
            console.log("✅ Upload cancelled and file removed");
          }
        });
      }
    },

    retryUpload: function (file, dropzone) {
      const self = this;

      // ✅ CRITICAL: Restore original filename and MIME type before retry
      // This handles Dropzone chunking issue where filename becomes "blob"
      // and MIME type becomes "application/octet-stream" on retry
      for (const storedName in fileDataStore) {
        const stored = fileDataStore[storedName];
        if (stored.file === file) {
          // Found the stored data for this file - restore original metadata
          console.log("🔄 Restoring original metadata for retry:");
          console.log("  Original name:", stored.originalName);
          console.log("  Original MIME:", stored.mimeType);
          console.log("  Current name:", file.name);
          console.log("  Current MIME:", file.type);

          file.name = stored.originalName;
          file.type = stored.mimeType;

          console.log("✅ Metadata restored - name:", file.name, "type:", file.type);
          break;
        }
      }

      // Fallback for files whose fileDataStore entry was overwritten by
      // another file with the same name (common with recursive folders).
      if (file._mediaDropOriginalName) {
        file.name = file._mediaDropOriginalName;
      }
      if (file._mediaDropMimeType) {
        file.type = file._mediaDropMimeType;
      }

      // Reset file upload state
      file.upload = {
        progress: 0,
        total: file.size,
        bytesSent: 0,
      };
      file.status = Dropzone.QUEUED;

      // Update visual state
      this.setFileStatus(file, "uploading");

      // Reset progress bar
      $(file.previewElement).find(".dz-upload").css("width", "0%");

      // Re-queue the file for upload by processing it
      dropzone.processFile(file);
    },

    showClearSuccessButton: function ($container, dropzone, dropzoneSelector) {
      const self = this;
      let successCount = 0;
      let errorCount = 0;

      $(dropzone.files).each(function () {
        if (this.uploadStatus === "success") {
          successCount++;
        } else if (this.uploadStatus === "error") {
          errorCount++;
        }
      });

      // Find the dropzone container
      const $dropzoneContainer = $container.find(dropzoneSelector || ".media-drop-dropzone");

      // Remove all existing clear buttons anywhere in the container
      $container.find(".dz-clear-success-button").remove();

      if (successCount > 0) {
        const $clearBtn = $("<button>", {
          type: "button",
          class: "dz-clear-success-button button button--primary",
          text: Drupal.t("Clear completed uploads") + " (" + successCount + ")",
        }).on("click", function (e) {
          e.preventDefault();
          $(dropzone.files).each(function () {
            if (this.uploadStatus === "success") {
              dropzone.removeFile(this);
            }
          });
          // Call showClearSuccessButton again to hide the button
          self.showClearSuccessButton($container, dropzone, dropzoneSelector);
          if (typeof Drupal.announce === "function") {
            Drupal.announce(Drupal.t("Completed uploads cleared"));
          }
        });

        $dropzoneContainer.after($clearBtn);
      }
    }
      };

      // Server-phase polling (requires options.progressUrl).
      function stopProgressPolling(file) {
        if (file._progressTimer) {
          clearInterval(file._progressTimer);
          file._progressTimer = null;
        }
      }

      function startProgressPolling(file) {
        if (file._progressTimer || !file._uploadProgressToken || !options.progressUrl) {
          return;
        }
        var url = options.progressUrl.replace("__TOKEN__", file._uploadProgressToken);
        file._progressTimer = setInterval(function () {
          if (!file.previewElement) {
            stopProgressPolling(file);
            return;
          }
          $.getJSON(url)
            .done(function (resp) {
              if (resp && resp.text && file.previewElement && file.uploadStatus !== "success") {
                var el = file.previewElement.querySelector(".dz-status-text");
                if (el) {
                  el.textContent = resp.text;
                  file._progressTextSeen = true;
                }
              }
            })
            .fail(function () {
              // Best-effort only: a failed poll never breaks the upload.
            });
        }, 600);
      }

      var dropzone = new Dropzone(element, {
        thumbnailWidth: options.thumbnailWidth || 180,
        thumbnailHeight: options.thumbnailHeight || 180,
        maxThumbnailFilesize: options.maxFileSize || 50,
        parallelUploads: 1,
        chunking: true,
        forceChunking: true,
        chunkSize: options.chunkSize || 2 * 1024 * 1024,
        retryChunks: true,
        retryChunksLimit: 3,
        createImageThumbnails: true,
        url: options.url,
        paramName: "file",
        maxFilesize: options.maxFileSize || 125,
        acceptedFiles: options.acceptedFiles || "image/*,video/*",
        addRemoveLinks: false,
        dictDefaultMessage: Drupal.t("Drag and drop your files here"),
        dictFallbackMessage: Drupal.t("Your browser does not support drag'n'drop"),
        dictFileTooBig: Drupal.t("File is too big (max: {{maxFilesize}}MB)"),
        dictInvalidFileType: Drupal.t("Invalid file type"),
        dictRemoveFile: Drupal.t("Remove from list"),
        dictCancelUpload: Drupal.t("Cancel"),

        accept: function (file, done) {
          if (typeof options.validateFile === "function") {
            var validation_error = options.validateFile.call(this, file);
            if (validation_error) {
              done(validation_error);
              return;
            }
          }
          if (file.type.startsWith("image/")) {
            if (file.size > (options.maxPhotoSize || 50) * 1024 * 1024) {
              done(Drupal.t("Image file is too big (max: {{maxFilesize}}MB)", { "{{maxFilesize}}": options.maxPhotoSize || 50 }));
              return;
            }
          } else if (file.type.startsWith("video/")) {
            if (file.size > (options.maxVideoSize || 125) * 1024 * 1024) {
              done(Drupal.t("Video file is too big (max: {{maxFilesize}}MB)", { "{{maxFilesize}}": options.maxVideoSize || 125 }));
              return;
            }
          }
          if (!options.duplicateCheckUrl) {
            done();
            return;
          }
          var data = typeof options.duplicateData === "function"
            ? options.duplicateData.call(this, file)
            : { filename: file.name, file_size: file.size };
          scheduleDuplicateCheck(function () {
            return $.ajax({
              url: options.duplicateCheckUrl,
              type: "POST",
              dataType: "json",
              data: data,
              timeout: 30000,
              headers: { "X-Requested-With": "XMLHttpRequest" },
            });
          }, function (response) {
            if (response && response.exists) {
              file.isDuplicate = true;
              helpers.setFileStatus(file, "error", response.message || Drupal.t("This file already exists"), true, dropzone);
              done("");
            } else {
              done();
            }
          });
        },

        sending: function (file, xhr, formData) {
          if (file.isChecking) {
            return false;
          }
          if (file.isDuplicate) {
            return false;
          }
          if (options.progressUrl && file._uploadProgressToken) {
            formData.append("upload_progress_token", file._uploadProgressToken);
            startProgressPolling(file);
          }
          if (typeof options.onSending === "function") {
            if (options.onSending.call(this, file, xhr, formData, helpers) === false) {
              return false;
            }
          }
          helpers.setFileStatus(file, "uploading", "", false, this);
        },

        success: function (file, response) {
          stopProgressPolling(file);
          if (response.results && response.results[0]) {
            const result = response.results[0];
            if (result.success) {
              helpers.setFileStatus(file, "success", "", false, this);
              if (options.announceSuccess !== false && typeof Drupal.announce === "function") {
                Drupal.announce(Drupal.t("File uploaded successfully"));
              }
            } else {
              let error_msg = result.error;
              let is_duplicate = false;
              if (result.is_duplicate) {
                error_msg = Drupal.t("This file already exists (same name and size)");
                is_duplicate = true;
              }
              helpers.setFileStatus(file, "error", error_msg, is_duplicate, this);
              if (typeof Drupal.announce === "function") {
                Drupal.announce(Drupal.t("Error during upload") + ": " + error_msg, "assertive");
              }
            }
          }
          if (typeof options.onSuccess === "function") {
            options.onSuccess.call(this, file, response);
          }
        },

        error: function (file, errorMessage, xhr) {
          stopProgressPolling(file);
          console.error("❌ Error event:", file.name);
          console.error("💬 Error message:", errorMessage);
          console.error("🔗 XHR status:", xhr ? xhr.status : "no xhr");
          console.error("📡 XHR response:", xhr ? xhr.response : "no response");

          let displayError = errorMessage;

          // Check if this is a user-initiated cancel (no xhr status and "canceled" in message)
          if (!xhr || !xhr.status) {
            if (
              errorMessage &&
              (errorMessage.includes("canceled") ||
                errorMessage.includes("Canceled"))
            ) {
              displayError = Drupal.t("Upload cancelled by user");
              console.log("✋ User cancelled the upload");
            }
          }

          // If we got an HTML response (error pages), extract a meaningful message
          if (xhr && xhr.status) {
            if (xhr.status === 503) {
              displayError = Drupal.t(
                "Server temporarily unavailable (timeout). Please try again later."
              );
            } else if (xhr.status === 500) {
              displayError = Drupal.t(
                "Server error (500). Please contact support."
              );
            } else if (xhr.status === 403) {
              displayError = Drupal.t("Permission denied.");
            } else if (xhr.status === 404) {
              displayError = Drupal.t("Upload endpoint not found.");
            } else if (xhr.status >= 500) {
              displayError = Drupal.t(
                "Server error (@status). Please try again.",
                { "@status": xhr.status }
              );
            }
          }

          // If errorMessage looks like HTML, use the status-based error instead
          if (
            errorMessage &&
            (errorMessage.includes("<html") ||
              errorMessage.includes("<!DOCTYPE"))
          ) {
            // It's an HTML response, use our custom message
          } else if (errorMessage && !displayError.includes("cancelled")) {
            displayError = errorMessage;
          }

          helpers.setFileStatus(file, "error", displayError, false, this);
          console.error("Upload error:", errorMessage, xhr);
          if (typeof Drupal.announce === "function") {
            Drupal.announce(
              Drupal.t("Error during upload: @error", {
                "@error": displayError,
              }),
              "assertive"
            );
          }
        },

        previewTemplate:
          `
          <div class="dz-preview">
            <div class="dz-image"><img data-dz-thumbnail /></div>
            <div class="dz-details">
              <div class="dz-filename"><span data-dz-name></span></div>
              <div class="dz-size" data-dz-size></div>
              <div class="dz-status-indicator">
                <span class="dz-status-icon"></span>
                <span class="dz-status-text"></span>
              </div>
              <div class="dz-error-message"><span data-dz-errormessage></span></div>
            </div>
            <div class="dz-progress"><span class="dz-upload" data-dz-uploadprogress></span></div>
            <div class="dz-success-mark"><svg width="24" height="24" viewBox="0 0 54 54" class="icon icon-success"><circle cx="27" cy="27" r="27" fill="#4CAF50"/><path d="M15 29 L24 38 L39 19" stroke="#fff" stroke-width="5" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
            <div class="dz-error-mark"><svg width="24" height="24" viewBox="0 0 54 54" class="icon icon-error"><circle cx="27" cy="27" r="27" fill="#F44336"/><path d="M16 16l22 22m0-22l-22 22" stroke="#fff" stroke-width="5" stroke-linecap="round"/></svg></div>
            <div class="dz-warning-mark"><svg width="24" height="24" viewBox="0 0 54 54" class="icon icon-warning"><circle cx="27" cy="27" r="27" fill="#FF9800"/><text x="27" y="38" font-size="32" font-weight="bold" fill="#fff" text-anchor="middle">!</text></svg></div>
            <div class="dz-action-buttons">
              <button type="button" class="dz-abort-button button button--small button--danger dz-hidden">
                <span class="abort-icon">⊘</span> ` +
          Drupal.t("Abort upload") +
          `
              </button>
              <button type="button" class="dz-retry-button button button--small dz-hidden">
                <span class="retry-icon">↻</span> ` +
          Drupal.t("Retry") +
          `
              </button>
              <a href="javascript:undefined;" class="dz-remove button button--small button--danger" data-dz-remove>` +
          Drupal.t("Remove from list") +
          `</a>
            </div>
          </div>
        `,

        queuecomplete: function () {
          if (options.showClearButton && options.$rootContainer) {
            helpers.showClearSuccessButton(options.$rootContainer, this, options.dropzoneContainerSelector);
          }
          if (typeof options.onQueueComplete === "function") {
            options.onQueueComplete.call(this, this);
          }
        },
      });

      dropzone.mediaUploadHelpers = helpers;

      // Original metadata is stored as soon as a file is added: this
      // protects against Dropzone chunking corruption where the filename
      // becomes "blob" and the MIME type "application/octet-stream", and
      // powers the retry restore in helpers.retryUpload().
      dropzone.on("addedfile", function (file) {
        if (options.progressUrl && !file._uploadProgressToken) {
          file._uploadProgressToken =
            "up-" + Date.now().toString(36) + "-" + Math.random().toString(36).slice(2, 10);
        }
        if (!file._mediaDropOriginalName) {
          file._mediaDropOriginalName = file.name;
        }
        if (!file._mediaDropMimeType) {
          file._mediaDropMimeType = file.type;
        }
        if (!file._mediaDropRelativePath) {
          file._mediaDropRelativePath = MediaUploadDropzone.getRelativePath(file);
        }
        helpers.fileData(file);
        helpers.setFileStatus(file, "uploading", Drupal.t("Checking for duplicates..."), false, dropzone);
        // Not actually sending yet: with parallelUploads=1 every dropped
        // file passes through addedfile at once, so show "Queued" until
        // the sending handler switches it to "Uploading...".
        var queuedEl = file.previewElement
          ? file.previewElement.querySelector(".dz-status-text")
          : null;
        if (queuedEl) {
          queuedEl.textContent = Drupal.t("Queued");
        }
      });

      // Optional processing phase: at 100% of the bytes sent, the server
      // is still working (store, create, attach...). Consumers can swap
      // the "Uploading..." text for a processing label (e.g. "To album…"
      // in the light table) without touching the success/error flow.
      dropzone.on("uploadprogress", function (file, progress) {
        if (progress >= 100 && options.processingText && !file._progressTextSeen && file.previewElement) {
          var statusEl = file.previewElement.querySelector(".dz-status-text");
          if (statusEl) {
            statusEl.textContent = options.processingText;
          }
        }
      });

      dropzone.on("removedfile", function (file) {
        stopProgressPolling(file);
      });

      // Recursive folder drag & drop (shared binder).
      MediaUploadDropzone.bindFolderDrop(dropzone.element, dropzone, options.onFolderCollected);

      return dropzone;
    },
  };

  Drupal.MediaUploadDropzone = MediaUploadDropzone;
})(Drupal, jQuery);
