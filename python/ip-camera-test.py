import cv2

# --- CONFIGURATION ---
IP_WITH_PORT = "192.168.0.123:8888" 
USERNAME = "jun"  
PASSWORD = "jun"  

# We switch back to '/video' for a continuous high-speed MJPEG stream
# OpenCV natively handles digest authentication when formatted like this:
STREAM_URL = f"http://{USERNAME}:{PASSWORD}@{IP_WITH_PORT}/video"

print("Connecting to high-speed stream...")
cap = cv2.VideoCapture(STREAM_URL)

if not cap.isOpened():
    print("Failed to open high-speed stream. Double check credentials or IP.")
    exit()

print("Connected! Streaming at full speed. Press 'q' to quit.")

while True:
    ret, frame = cap.read()
    if not ret:
        print("Dropped frame...")
        continue

    # Resize frame to 640x480 to keep processing overhead low
    small_frame = cv2.resize(frame, (1080, 1920))
    
    # --- THIS IS WHERE YOU WILL ADD YOUR FACE RECOGNITION CODE ---
    # Example:
    # faces = detect_faces(small_frame)
    
    cv2.imshow("High-Speed FYP Stream", small_frame)

    if cv2.waitKey(1) & 0xFF == ord('q'):
        break

cap.release()
cv2.destroyAllWindows()